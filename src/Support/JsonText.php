<?php

namespace EduLazaro\Laranon\Support;

/**
 * A text holding JSON, seen as its strings mean and not as they are escaped:
 * in {"note":"Datos:\n12345678Z"} the DNI starts a line, while the raw text
 * reads "n12345678Z", which is no DNI. The same goes for "Garc\u00eda" and
 * "123\/2023".
 *
 * It is a list of pieces, in order: the content of each JSON string, decoded,
 * and what goes between them (quotes, punctuation, numbers, any text around
 * the JSON), as written. A string that holds a JSON document of its own is read
 * the same way. Only the strings that change are encoded again, so the rest
 * of the text stays byte for byte.
 */
final class JsonText
{
    /** @var array<int, array{raw: string, value: string|self|null}> a string without its quotes; value null: between strings */
    private array $parts = [];

    /** Whether the whole text is valid JSON, so a bare value in it is a number. */
    private bool $valid;

    public function __construct(string $text)
    {
        $this->valid = json_decode($text) !== null;

        // Odd positions are the quoted strings. False when PCRE gives up.
        $split = preg_split('/("(?:[^"\\\\]++|\\\\.)*+")/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        $between = '';

        foreach ($split as $i => $raw) {
            $value = $i % 2 === 1 ? json_decode($raw) : null;

            // Quotes that are not a JSON string (text around it) stay as written.
            if (! is_string($value)) {
                $between .= $raw;

                continue;
            }

            // The quotes go with what is between the strings, so they still
            // tell where a value ends (a URL stops at one).
            $this->parts[] = ['raw' => $between . '"', 'value' => null];
            $this->parts[] = ['raw' => substr($raw, 1, -1), 'value' => self::isDocument($value) ? new self($value) : $value];

            $between = '"';
        }

        $this->parts[] = ['raw' => $between, 'value' => null];
    }

    /**
     * The text to look for personal data in: every piece, joined.
     */
    public function text(): string
    {
        return implode('', array_column($this->pieces(), 0));
    }

    /**
     * Write the text again with each piece passed through a callback, and
     * each string that changed encoded back.
     *
     * @param callable(string): string $string for the decoded content of a string
     * @param callable(string, bool): string $between for what is not in a string, and whether the document it is in is valid JSON
     */
    public function rewrite(callable $string, callable $between): string
    {
        $out = '';

        foreach ($this->parts as ['raw' => $raw, 'value' => $value]) {
            if ($value === null) {
                $out .= $between($raw, $this->valid);

                continue;
            }

            $old = $value instanceof self ? $value->raw() : $value;
            $new = $value instanceof self ? $value->rewrite($string, $between) : $string($value);

            $out .= $new === $old ? $raw : self::escape($new);
        }

        return $out;
    }

    /**
     * The spans found in text(), cut where one runs over several pieces (a
     * known entity that contains JSON punctuation), so replacing them never
     * breaks the JSON.
     *
     * @param array<int, Span> $spans ordered by position, not overlapping
     * @return array<int, Span>
     */
    public function fit(array $spans): array
    {
        $fitted = [];
        $start = 0;
        $next = 0;

        foreach ($this->pieces() as [$piece, $isString]) {
            $end = $start + strlen($piece);

            // Pieces and spans advance together: one pass over both.
            while ($next < count($spans) && $spans[$next]->end() <= $start) {
                $next++;
            }

            for ($i = $next; $i < count($spans) && $spans[$i]->start < $end; $i++) {
                $span = $spans[$i];
                $from = max($start, $span->start);
                $to = min($end, $span->end());

                if ($to - $from === $span->length) {
                    $fitted[] = $span;
                } elseif ($isString) {
                    $fitted[] = new Span($from, $to - $from, $span->type, substr($piece, $from - $start, $to - $from), $span->confidence, $span->gender);
                }
            }

            $start = $end;
        }

        return $fitted;
    }

    /**
     * Write the text again with the given spans of text() replaced. A number
     * becomes a string: {"phone":612345678} is {"phone":"«TEL_1»"}.
     *
     * @param array<int, Span> $spans as fit() returns them
     * @param array<int, string> $replacements one for each span
     */
    public function replace(array $spans, array $replacements): string
    {
        $start = 0;
        $next = 0;

        // Called with each piece in order, so it only moves forward.
        $edit = function (string $piece) use (&$start, &$next, $spans, $replacements): string {
            $end = $start + strlen($piece);
            $cursor = $start;
            $out = '';

            for (; $next < count($spans) && $spans[$next]->end() <= $end; $next++) {
                $out .= substr($piece, $cursor - $start, $spans[$next]->start - $cursor) . $replacements[$next];
                $cursor = $spans[$next]->end();
            }

            $out .= substr($piece, $cursor - $start);
            $start = $end;

            return $out;
        };

        return $this->rewrite($edit, function (string $piece, bool $valid) use ($edit): string {
            if (! $valid) {
                return $edit($piece);
            }

            // Between the strings of a valid document, only numbers can hold data.
            $out = '';

            foreach (preg_split('/(-?\d[\d.eE+\-]*)/', $piece, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
                $new = $edit($part);
                $out .= $new === $part ? $part : '"' . self::escape($new) . '"';
            }

            return $out;
        });
    }

    /**
     * Whether a string holds a JSON object or array of its own, which some
     * code will decode in turn.
     */
    public static function isDocument(string $value): bool
    {
        return in_array(ltrim($value)[0] ?? '', ['{', '['], true) && json_decode($value) !== null;
    }

    /**
     * The inside of a JSON string, without its quotes.
     */
    public static function escape(string $value): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

        return substr(json_encode($value, $flags), 1, -1);
    }

    private function raw(): string
    {
        return implode('', array_column($this->parts, 'raw'));
    }

    /**
     * @return array<int, array{0: string, 1: bool}> each piece, and whether it is the content of a string
     */
    private function pieces(): array
    {
        $pieces = [];

        $this->rewrite(
            function (string $piece) use (&$pieces): string {
                $pieces[] = [$piece, true];

                return $piece;
            },
            function (string $piece) use (&$pieces): string {
                $pieces[] = [$piece, false];

                return $piece;
            },
        );

        return $pieces;
    }
}
