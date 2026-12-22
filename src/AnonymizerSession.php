<?php

namespace EduLazaro\Laranon;

use EduLazaro\Laranon\Streaming\StreamDeanonymizer;
use EduLazaro\Laranon\Support\JsonText;
use EduLazaro\Laranon\Support\TokenMap;

/**
 * A stateful, throwaway anonymization session. It owns ONE in-memory TokenMap
 * and accumulates into it across every call, so all the pieces of a single
 * prompt (user message, retrieved context, tool results) share the same
 * tokens and stay consistent. Nothing is persisted: create it, use it for the
 * turn, let it die with the request.
 *
 *     $anon = Anonymizer::create();
 *     $messages = $anon->anonymize($messages, 'content');   // whole prompt
 *     $args     = $anon->restoreJson($toolCall, 'arguments'); // before running a tool
 *     $result   = $anon->anonymizeJson($resultJson);      // before sending it back
 *     $reply    = $anon->restore($response);              // before showing it
 *
 * The Json methods are for strings that hold JSON; all four accept:
 *   - a string                      -> returns the transformed string
 *   - a list of strings             -> returns the transformed list
 *   - a list of arrays + key(s)     -> transforms the value at each dot-path
 *     key in every element, in place. Keys support dot notation ('a.b') and
 *     the '*' wildcard ('tool_calls.*.arguments'). Missing keys and
 *     non-string values are skipped; the input shape is returned unchanged
 *     except for the targeted leaves.
 */
class AnonymizerSession
{
    /**
     * $tokenOpen and $tokenClose are no longer used and are kept so 1.x calls
     * still work.
     */
    public function __construct(
        protected Anonymizer $engine,
        protected TokenMap $map,
        protected string $tokenOpen = '«',
        protected string $tokenClose = '»',
    ) {
    }

    /**
     * @param string|array $input
     * @param string|array<int, string>|null $keys
     * @return string|array
     */
    public function anonymize(string|array $input, string|array|null $keys = null): string|array
    {
        $languages = $this->languagesOf($input, $keys, fn (string $s): string => $s);

        return $this->transform($input, $keys, fn (string $s): string => $this->engine->anonymizeString($s, $this->map, $languages));
    }

    /**
     * Like anonymize(), for strings that hold JSON (the result of a tool, the
     * arguments of a tool call). As plain text, a line break in a value is
     * written "\n", so a DNI or a name that starts a line reads "n12345678Z"
     * and goes out in the clear; here each value is read decoded, and the
     * JSON stays valid. See JsonText.
     *
     * @param string|array $input
     * @param string|array<int, string>|null $keys
     * @return string|array
     */
    public function anonymizeJson(string|array $input, string|array|null $keys = null): string|array
    {
        $languages = $this->languagesOf($input, $keys, fn (string $s): string => (new JsonText($s))->text());

        return $this->transform($input, $keys, fn (string $s): string => $this->engine->anonymizeJsonString($s, $this->map, $languages));
    }

    /**
     * The languages of the input, told once from all its strings together: a
     * short message ("Sí, de acuerdo") is read in the conversation's.
     *
     * @param callable(string): string $read what a string says
     * @return array<int, string>
     */
    protected function languagesOf(string|array $input, string|array|null $keys, callable $read): array
    {
        $strings = [];

        $this->transform($input, $keys, function (string $s) use (&$strings, $read): string {
            $strings[] = $read($s);

            return $s;
        });

        return $this->engine->languagesFor(implode("\n", $strings), $this->map);
    }

    /**
     * @param string|array $input
     * @param string|array<int, string>|null $keys
     * @return string|array
     */
    public function restore(string|array $input, string|array|null $keys = null): string|array
    {
        return $this->transform($input, $keys, fn (string $s): string => $this->map->restore($s));
    }

    /**
     * Like restore(), for strings a program will decode as JSON (the
     * arguments of a tool call): the values go back escaped, so the JSON
     * stays valid. See TokenMap::restoreJson().
     *
     * @param string|array $input
     * @param string|array<int, string>|null $keys
     * @return string|array
     */
    public function restoreJson(string|array $input, string|array|null $keys = null): string|array
    {
        return $this->transform($input, $keys, fn (string $s): string => $this->map->restoreJson($s));
    }

    /**
     * Streaming-safe restorer bound to this session's map (SSE chunks).
     */
    public function stream(): StreamDeanonymizer
    {
        return new StreamDeanonymizer($this->map);
    }

    /**
     * The underlying map, in case the caller wants to inspect or persist it.
     */
    public function map(): TokenMap
    {
        return $this->map;
    }

    /**
     * @param string|array $input
     * @param string|array<int, string>|null $keys
     * @return string|array
     */
    protected function transform(string|array $input, string|array|null $keys, callable $cb): string|array
    {
        if (is_string($input)) {
            return $cb($input);
        }

        // List of strings: no keys given.
        if ($keys === null) {
            return array_map(fn ($v) => is_string($v) ? $cb($v) : $v, $input);
        }

        // List of structures: transform the targeted key path(s) in each item.
        $paths = array_map(fn (string $k): array => explode('.', $k), (array) $keys);

        foreach ($input as $i => $item) {
            if (is_array($item)) {
                foreach ($paths as $segments) {
                    $this->applyPath($item, $segments, $cb);
                }
                $input[$i] = $item;
            }
        }

        return $input;
    }

    /**
     * Walk a dot-path (with optional '*' wildcard) into an array and apply the
     * callback to each string leaf it reaches, mutating in place.
     *
     * @param array<int|string, mixed> $item
     * @param array<int, string> $segments
     */
    protected function applyPath(array &$item, array $segments, callable $cb): void
    {
        $segment = $segments[0];
        $rest = array_slice($segments, 1);

        if ($segment === '*') {
            foreach ($item as &$child) {
                if ($rest === []) {
                    if (is_string($child)) {
                        $child = $cb($child);
                    }
                } elseif (is_array($child)) {
                    $this->applyPath($child, $rest, $cb);
                }
            }

            return;
        }

        if (! array_key_exists($segment, $item)) {
            return;
        }

        if ($rest === []) {
            if (is_string($item[$segment])) {
                $item[$segment] = $cb($item[$segment]);
            }

            return;
        }

        if (is_array($item[$segment])) {
            $this->applyPath($item[$segment], $rest, $cb);
        }
    }
}
