<?php

namespace EduLazaro\Laranon;

use EduLazaro\Laranon\Streaming\StreamDeanonymizer;
use EduLazaro\Laranon\Support\JsonText;
use EduLazaro\Laranon\Support\TokenMap;
use InvalidArgumentException;

/**
 * A stateful, throwaway anonymization session. It owns ONE in-memory TokenMap
 * and accumulates into it across every call, so all the pieces of a single
 * prompt (user message, retrieved context, tool results) share the same
 * tokens and stay consistent. Nothing is persisted: create it, use it for the
 * turn, let it die with the request.
 *
 *     $anon = Anonymizer::create();
 *     $messages = $anon->anonymize($messages, 'content');   // whole prompt
 *     $args     = $anon->restore($toolCall, 'arguments');   // before running a tool
 *     $result   = $anon->anonymize($resultJson);            // before sending it back
 *     $reply    = $anon->restore($response);              // before showing it
 *
 * A string that is a JSON object or array is read as JSON. The Json methods
 * are for JSON with text around it, or cut. All four accept:
 *   - a string                      -> returns the transformed string
 *   - a list of strings             -> returns the transformed list
 *   - a list of arrays + key(s)     -> transforms the value at each dot-path
 *     key in every element, in place. Keys support dot notation ('a.b') and
 *     the '*' wildcard ('tool_calls.*.arguments'). Missing keys and
 *     non-string values are skipped; the input shape is returned unchanged
 *     except for the targeted leaves.
 *   - one array + key(s)            -> the same, in the array and in the ones
 *     inside it
 * An object where the data should be throws an InvalidArgumentException.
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
        $languages = $this->languagesOf($input, $keys, fn (string $s): string => JsonText::isDocument($s) ? (new JsonText($s))->text() : $s);

        return $this->transform($input, $keys, fn (string $s): string => $this->engine->anonymizeString($s, $this->map, $languages));
    }

    /**
     * Like anonymize(), for strings that hold JSON and may have text around it
     * or be cut, which anonymize() reads as plain text. There, a line break in
     * a value is written "\n", so a DNI or a name that starts a line reads
     * "n12345678Z" and goes out in the clear; here each value is read decoded,
     * and the JSON stays valid. See JsonText.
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
     * Like restore(), for strings that hold JSON and may have text around it
     * or be cut: the values go back escaped, so the JSON stays valid. See
     * TokenMap::restoreJson().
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

        foreach ($this->targets($input, $keys) as $path) {
            $leaf = &$input;

            foreach ($path as $key) {
                $leaf = &$leaf[$key];
            }

            $leaf = $cb($leaf);
            unset($leaf);
        }

        return $input;
    }

    /**
     * Where the strings to transform are, each once: every string of a list
     * when there are no keys, and otherwise the ones the keys reach, from the
     * input itself when it is one record and from each element of it.
     *
     * @param string|array<int, string>|null $keys
     * @return array<string, array<int, int|string>> the keys that lead to each one
     */
    protected function targets(array $input, string|array|null $keys): array
    {
        $targets = [];

        if ($keys === null) {
            foreach (array_keys($input) as $key) {
                if (! is_array($input[$key])) {
                    $this->follow($input[$key], [], [$key], $targets);
                }
            }

            return $targets;
        }

        $paths = array_map(fn (string $key): array => explode('.', $key), (array) $keys);
        $own = array_is_list($input) ? [] : array_filter($paths, fn (array $path): bool => $path[0] === '*' || array_key_exists($path[0], $input));

        foreach ($own as $path) {
            $this->follow($input, $path, [], $targets);
        }

        foreach ($input as $key => $item) {
            // Next to the keys of a record, an object is just another field.
            if (is_array($item) || ($own === [] && is_object($item))) {
                foreach ($paths as $path) {
                    $this->follow($item, $path, [$key], $targets);
                }
            }
        }

        return $targets;
    }

    /**
     * Follow a path (with optional '*' wildcards) down to its strings. An
     * object in the way throws: skipping it would let its data out in the
     * clear with nobody knowing.
     *
     * @param array<int, string> $path what is left of it
     * @param array<int, int|string> $at the keys that led here
     * @param array<string, array<int, int|string>> $targets
     */
    private function follow(mixed $value, array $path, array $at, array &$targets): void
    {
        if (is_object($value)) {
            throw new InvalidArgumentException(sprintf(
                'Laranon cannot look inside an object of type [%s], at [%s]. Turn it into an array or a string first.',
                get_debug_type($value),
                implode('.', $at),
            ));
        }

        if ($path === []) {
            if (is_string($value)) {
                $targets[implode("\0", $at)] = $at;
            }

            return;
        }

        if (! is_array($value)) {
            return;
        }

        $segment = array_shift($path);

        foreach ($segment === '*' ? array_keys($value) : [$segment] as $key) {
            if (array_key_exists($key, $value)) {
                $this->follow($value[$key], $path, [...$at, $key], $targets);
            }
        }
    }
}
