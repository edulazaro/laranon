<?php

namespace EduLazaro\Laranon\NameModel;

use EduLazaro\Laranon\Contracts\NameReader;
use EduLazaro\Laranon\Recognizers\NameRecognizer;
use EduLazaro\Laranon\Support\Span;
use EduLazaro\Laranon\Support\SpanResolver;
use EduLazaro\Laranon\Support\ValueKey;
use Illuminate\Support\Str;

/**
 * Decides which words are a person's name with the name model, which reads
 * the sentence, instead of the lists alone, which only know the word. A name
 * the lists found stays when the model finds it plausible, or when it is
 * nothing but a name and comes with another one or with an honorific, and one
 * they do not know is added when the model is sure. In doubt the word is
 * left: a legal text is full of surnames that are just words (Consejo, Rey,
 * Campo).
 */
final class NameFilter
{
    /** From here on a word is a name, whatever the lists say. */
    private const SURE = 0.98;

    /** From here on a word is a name if the lists say so too. */
    private const PLAUSIBLE = 0.3;

    /** The same for a word that is an ordinary one too. */
    private const PLAUSIBLE_ORDINARY = 0.5;

    /** Texts whose reading is kept, so that a conversation is not read again on each call. */
    private const KEPT_READINGS = 2000;

    private const WORD = '[\p{L}\p{N}\p{M}]+';

    private const GIVEN_NAME_HONORIFIC = '/(?<!\p{L})(?:D\.|D\.?ª|D[ñÑ][aA]\.|(?i:don|doña))\s*$/u';

    private const SURNAME_HONORIFIC = '/(?<!\p{L})(?:S[rR][aA]?\.|D[rR][aA]?\.)\s*$/u';

    /** Titles the model may take as the start of the name. They stay in cleartext, as in the recognizers. */
    private const TITLES = [
        'don', 'dona', 'sr', 'sra', 'srta', 'senor', 'senora', 'senorita', 'senyor', 'senyora', 'dr', 'dra', 'doctor',
        'doctora', 'mr', 'mrs', 'ms', 'miss', 'sir', 'lady', 'monsieur', 'madame', 'mme', 'signor', 'signora', 'sig',
        'herr', 'frau', 'senhor', 'senhora', 'dom', 'dna', 'ilmo', 'ilma', 'ilmos', 'ilmas', 'excmo', 'excma', 'excmos',
        'excmas',
    ];

    /** What comes before a word that is not a surname, in Spanish and Catalan. */
    private const ARTICLE = '/(?<!\p{L})(?:(?:el|la|los|las|un|una|al|del|els|les|pel|dels|als|san|santa|santo|sant)\s+|l[\'’])$/iu';

    /** What comes after the first word of a place: "Campo de Gibraltar". */
    private const PLACE = '/\G\s+(?i:de|del|d[\'’])\s*(?i:la\s+|los\s+|las\s+|les\s+|l[\'’])?\p{Lu}/u';

    private const ROMAN_NUMERAL = '/^(?=.)M{0,3}(?:C[MD]|D?C{0,3})(?:X[CL]|L?X{0,3})(?:I[XV]|V?I{0,3})$/';

    /** @var array<string, array<int, float>> hash of a text => its reading. Offsets only, never the words. */
    private array $readings = [];

    /** @var array<string, array<string, true>> */
    private array $lists = [];

    public function __construct(private readonly NameReader $reader, private readonly ?string $dataPath = null)
    {
    }

    /**
     * What the model says of a text: the byte offset of each word that may be
     * part of a person's name, and how likely it is.
     *
     * @param array<int, string> $languages the languages the text is read in
     * @return array<int, float>
     */
    public function read(string $text, array $languages): array
    {
        // A name has a capital, so a text without one has none to find.
        if (preg_match('/\p{Lu}/u', $text) !== 1) {
            return [];
        }

        $key = hash('xxh128', implode(',', array_keys($this->ordinaryWords($languages))) . '|' . $text);

        if (! isset($this->readings[$key])) {
            if (count($this->readings) >= self::KEPT_READINGS) {
                unset($this->readings[array_key_first($this->readings)]);
            }

            $this->readings[$key] = $this->readAgain($text, $languages);
        }

        return $this->readings[$key];
    }

    /**
     * The names of a text: the spans of the name recognizers the model agrees
     * with, and the ones it adds.
     *
     * @param array<int, Span> $spans the ones of the name recognizers
     * @param array<int, float> $reading see read()
     * @param array<int, string> $languages the languages the text is read in
     * @param array<int, NameRecognizer> $recognizers the ones of those languages
     * @param array<string, string> $known name words replaced before in this map (see ValueKey::name()) => their type
     * @return array<int, Span>
     */
    public function review(string $text, array $spans, array $reading, array $languages, array $recognizers, array $known): array
    {
        $covered = [];
        $listed = $known;

        foreach ($spans as $span) {
            foreach ($this->wordsIn($span->value) as [$word, $offset]) {
                $covered[$span->start + $offset] = true;
                $listed[ValueKey::name($word)] ??= $span->type;
            }
        }

        $groups = $this->groups($text, $this->chosen($text, $reading, $covered, $listed, $languages));

        $names = array_values(array_filter($groups, fn (array $group) => $this->isName($text, $group, $languages)));
        $accepted = array_replace([], ...$names);
        $named = $known + $this->wordsOfFullNames($names, $languages);

        // The "Campo" of a text about Juan Campo.
        foreach ($this->wordsIn($text) as [$word, $offset]) {
            if (isset($accepted[$offset]) || ! $this->isCapitalized($word) || ! isset($named[ValueKey::name($word)])) {
                continue;
            }

            if (isset($reading[$offset]) || ! $this->isUsedAsAWord($text, $offset, $word, $named, $languages)) {
                $names[] = [$offset => $word];
                $accepted[$offset] = $word;
            }
        }

        $kept = SpanResolver::resolve(array_filter($spans, function (Span $span) use ($accepted): bool {
            foreach ($this->wordsIn($span->value) as [, $offset]) {
                if (isset($accepted[$span->start + $offset])) {
                    return true;
                }
            }

            return false;
        }));

        $kept = array_map(fn (Span $span) => $this->withItsType($text, $span, $recognizers, $known), $kept);

        return array_merge($kept, $this->added($text, $names, $kept, $reading, $recognizers, $known));
    }

    /**
     * Whether a word is an ordinary one in these languages. "Campo", hidden in
     * "Juan Campo", is not hidden wherever it appears after that, only where
     * review() says so.
     *
     * @param array<int, string> $languages
     */
    public function isOrdinary(string $word, array $languages): bool
    {
        $parts = $this->wordsIn($word);

        foreach ($parts as [$part]) {
            $folded = $this->fold($part);

            foreach ($this->ordinaryWords($languages) as $words) {
                if (isset($words[$folded])) {
                    continue 2;
                }
            }

            return false;
        }

        return $parts !== [];
    }

    /**
     * @param array<int, string> $languages
     * @return array<int, float>
     */
    private function readAgain(string $text, array $languages): array
    {
        preg_match_all('/' . self::WORD . '|[^\s\p{L}\p{N}\p{M}]/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $words = $matches[0];
        $breaks = [];

        foreach ($words as $i => [$word, $offset]) {
            $after = $offset + strlen($word);
            $next = $words[$i + 1][1] ?? $after;

            if (in_array($word, ['.', ';', '?', '!', ':'], true) || str_contains(substr($text, $after, $next - $after), "\n")) {
                $breaks[$i] = true;
            }
        }

        $common = $this->list('es/names_common.php');
        $surnames = $this->list('es/surnames.php');

        $rewritten = Capitals::rewrite($text, $words, function (string $word) use ($languages, $common, $surnames): bool {
            $folded = $this->fold($word);

            return ! isset($common[$folded]) && ! isset($surnames[$folded]) && $this->isOrdinary($word, $languages);
        });

        $reading = [];

        foreach ($this->reader->read(array_replace(array_column($words, 0), $rewritten), $breaks) as $i => $probability) {
            if ($probability >= self::PLAUSIBLE && preg_match('/^\p{L}/u', $words[$i][0]) === 1) {
                $reading[$words[$i][1]] = $probability;
            }
        }

        return $reading;
    }

    /**
     * The words that are part of a name: the ones that can only be a name (see
     * onlyNames()), the ones the model is sure of, and the ones it finds
     * plausible that the lists have too, or that stand next to one of the
     * others ("Dolors Serra Pla"). An ordinary word needs more,
     * since titles and offices come next to names ("Rosa Ferrer Cònsol
     * Major"), and more still after an article ("el Presidente"), or to stand
     * between two of them ("Francisco Grande Covián").
     *
     * @param array<int, float> $reading
     * @param array<int, true> $covered offsets of the words the recognizers found
     * @param array<string, string> $listed name words found or replaced before
     * @param array<int, string> $languages
     * @return array<int, string> offset => word
     */
    private function chosen(string $text, array $reading, array $covered, array $listed, array $languages): array
    {
        ksort($reading);

        $words = $this->onlyNames($text, $covered, $languages);
        $plausible = [];

        foreach ($reading as $offset => $probability) {
            if (isset($words[$offset])) {
                continue;
            }

            $word = $this->wordAt($text, $offset);
            $capitalized = $this->isCapitalized($word);

            if (! isset($covered[$offset]) && in_array($this->fold($word), self::TITLES, true)) {
                continue;
            }

            if ($this->isNumeral($text, $offset, $word)) {
                continue;
            }

            $needed = match (true) {
                ! $this->isOrdinary($word, $languages) => self::PLAUSIBLE,
                preg_match(self::ARTICLE, $this->before($text, $offset)) === 1 => self::SURE,
                default => self::PLAUSIBLE_ORDINARY,
            };
            $isListed = isset($covered[$offset]) || isset($listed[ValueKey::name($word)]);

            if ($probability >= self::SURE || ($capitalized && $isListed && $probability >= $needed)) {
                $words[$offset] = $word;
            } elseif ($capitalized) {
                $plausible[$offset] = [$word, $probability >= $needed ? 1 : 2];
            }
        }

        // Forwards and backwards, so that each one added can bring the next.
        foreach ([$plausible, array_reverse($plausible, true)] as $candidates) {
            foreach ($candidates as $offset => [$word, $neighbours]) {
                $beside = array_filter(
                    [$this->previousWord($text, $offset), $this->nextWord($text, $offset + strlen($word))],
                    fn (?int $other) => $other !== null && isset($words[$other]) && $this->isCapitalized($words[$other]),
                );

                if (count($beside) >= $neighbours) {
                    $words[$offset] = $word;
                }
            }
        }

        ksort($words);

        return $words;
    }

    /**
     * The words of the lists that are a name whatever the model says:
     * "Zubizarreta" in "Ana Zubizarreta" or "Sr. Zubizarreta", which is no
     * ordinary word and stands next to another name or after an honorific.
     * The model misses many of the rare ones. A word alone is not enough, and
     * neither is a language with no list of ordinary words, where nothing
     * tells "Zubizarreta" from "Presidente".
     *
     * @param array<int, true> $covered offsets of the words the recognizers found
     * @param array<int, string> $languages
     * @return array<int, string> offset => word
     */
    private function onlyNames(string $text, array $covered, array $languages): array
    {
        if ($this->ordinaryWords($languages) === []) {
            return [];
        }

        $words = [];

        foreach (array_keys($covered) as $offset) {
            $word = $this->wordAt($text, $offset);

            // Two letters are an article more often than a name ("Castilla-La Mancha").
            if (strlen($word) > 2 && $this->isCapitalized($word) && ! $this->isNumeral($text, $offset, $word)) {
                $words[$offset] = $word;
            }
        }

        return array_filter($words, function (string $word, int $offset) use ($text, $words, $languages): bool {
            $previous = $this->previousWord($text, $offset);
            $next = $this->nextWord($text, $offset + strlen($word));
            $before = $this->before($text, $offset);

            $isNamed = ($previous !== null && isset($words[$previous]))
                || ($next !== null && isset($words[$next]))
                || preg_match(self::GIVEN_NAME_HONORIFIC, $before) === 1
                || preg_match(self::SURNAME_HONORIFIC, $before) === 1;

            return $isNamed && ! $this->isOrdinary($word, $languages);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * "VI" in "Felipe VI", or every "TÍTULO VI" after it would be hidden.
     * "Sr. LI" is not one.
     */
    private function isNumeral(string $text, int $offset, string $word): bool
    {
        return strlen($word) > 1 && preg_match(self::ROMAN_NUMERAL, $word) === 1 && $this->previousWord($text, $offset) !== null;
    }

    /**
     * The offset of the word right before this offset, with only a space or a
     * hyphen between, or null.
     */
    private function previousWord(string $text, int $offset): ?int
    {
        $before = mb_strcut($text, max(0, $offset - 80), min($offset, 80));

        if (preg_match('/(' . self::WORD . ')[ \x{2010}\x{2011}-]$/u', $before, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return $offset - strlen($before) + $match[1][1];
    }

    private function nextWord(string $text, int $offset): ?int
    {
        return preg_match('/\G[ \x{2010}\x{2011}-](?=' . self::WORD . ')/u', $text, $match, 0, $offset) === 1 ? $offset + strlen($match[0]) : null;
    }

    /**
     * The words that go together, as in one name: next to each
     * other or with a particle between them.
     *
     * @param array<int, string> $words offset => word
     * @return array<int, array<int, string>> each group, offset => word
     */
    private function groups(string $text, array $words): array
    {
        $groups = [];
        $end = null;

        foreach ($words as $offset => $word) {
            $gap = $end === null ? null : substr($text, $end, $offset - $end);

            if ($gap === null || strlen($gap) > 8 || strpbrk($gap, ".,;:()\r\n") !== false) {
                $groups[] = [];
            }

            $groups[array_key_last($groups)][$offset] = $word;
            $end = $offset + strlen($word);
        }

        return $groups;
    }

    /**
     * Whether a group of words is a name. One made only of ordinary words
     * ("Consejo Rector") is not, unless an honorific comes before it
     * ("Sr. Campo") or it opens with a common given name ("Rosa Campo").
     *
     * @param array<int, string> $group
     * @param array<int, string> $languages
     */
    private function isName(string $text, array $group, array $languages): bool
    {
        $words = array_filter($group, $this->isCapitalized(...));

        if ($words === []) {
            return false;
        }

        foreach ($words as $word) {
            if (! $this->isOrdinary($word, $languages)) {
                return true;
            }
        }

        $before = $this->before($text, array_key_first($group));

        return preg_match(self::GIVEN_NAME_HONORIFIC, $before) === 1
            || preg_match(self::SURNAME_HONORIFIC, $before) === 1
            || (count($words) > 1 && isset($this->list('es/names_common.php')[$this->fold(reset($words))]));
    }

    /**
     * Whether a surname already seen is just a word here: after an article
     * ("el Campo"), or part of another name ("Campo de Gibraltar", "Santa
     * Cruz", "Cruz Roja").
     *
     * @param array<string, mixed> $named the name words seen (see ValueKey::name())
     * @param array<int, string> $languages
     */
    private function isUsedAsAWord(string $text, int $offset, string $word, array $named, array $languages): bool
    {
        if (! $this->isOrdinary($word, $languages)) {
            return false;
        }

        $end = $offset + strlen($word);

        if (preg_match(self::ARTICLE, $this->before($text, $offset)) === 1 || preg_match(self::PLACE, $text, $match, 0, $end) === 1) {
            return true;
        }

        $next = $this->nextWord($text, $end);

        if ($next === null || mb_strtoupper($word) === $word) {
            return false;
        }

        $following = $this->wordAt($text, $next);

        return $this->isCapitalized($following) && ! isset($named[ValueKey::name($following)]) && $this->isOrdinary($following, $languages);
    }

    /**
     * The words of the names written in full, at least one of them not an
     * ordinary word.
     *
     * @param array<int, array<int, string>> $names
     * @param array<int, string> $languages
     * @return array<string, true> word (see ValueKey::name())
     */
    private function wordsOfFullNames(array $names, array $languages): array
    {
        $named = [];

        foreach ($names as $name) {
            $words = array_filter($name, fn (string $word) => $this->isCapitalized($word) && mb_strlen($word) > 1);

            if (count($words) > 1 && array_filter($words, fn (string $word) => ! $this->isOrdinary($word, $languages)) !== []) {
                foreach ($words as $word) {
                    $named[ValueKey::name($word)] = true;
                }
            }
        }

        return $named;
    }

    /**
     * A recognizer takes the first word of a name as the given name, and in
     * "García López" it is not. A word replaced before keeps its type.
     *
     * @param array<int, NameRecognizer> $recognizers
     * @param array<string, string> $known
     */
    private function withItsType(string $text, Span $span, array $recognizers, array $known): Span
    {
        if ($span->type !== 'person') {
            return $span;
        }

        $type = $known[ValueKey::name($span->value)] ?? null;

        if ($type === 'person' || ($type === null && (
            preg_match(self::GIVEN_NAME_HONORIFIC, $this->before($text, $span->start)) === 1
            || $this->isGivenName($span->value, $recognizers, false)
        ))) {
            return $span;
        }

        return new Span($span->start, $span->length, 'surname', $span->value, $span->confidence);
    }

    /**
     * A span for each name word that no recognizer found. The first word of a
     * name is the given name and the rest surnames, as in the recognizers,
     * except when it is a surname and not a usual given name ("García López").
     * A word replaced before keeps its type, so that it keeps its token.
     *
     * @param array<int, array<int, string>> $names
     * @param array<int, Span> $kept
     * @param array<int, float> $reading
     * @param array<int, NameRecognizer> $recognizers
     * @param array<string, string> $known
     * @return array<int, Span>
     */
    private function added(string $text, array $names, array $kept, array $reading, array $recognizers, array $known): array
    {
        $covered = [];
        $types = $known;

        foreach ($kept as $span) {
            foreach ($this->wordsIn($span->value) as [, $offset]) {
                $covered[$span->start + $offset] = true;
            }

            $types[ValueKey::name($span->value)] = $span->type;
        }

        $added = [];

        foreach ($names as $name) {
            $before = $this->before($text, array_key_first($name));
            $words = array_filter($name, $this->isCapitalized(...));
            $first = array_key_first($words);

            foreach ($words as $offset => $word) {
                if (isset($covered[$offset]) || ! $this->canBeHidden($text, $offset, $word)) {
                    continue;
                }

                $value = $this->withHyphenatedParts($text, $offset, $word, $words, $covered);

                foreach ($this->wordsIn($value) as [, $part]) {
                    $covered[$offset + $part] = true;
                }

                $isGiven = $offset === $first
                    && preg_match(self::SURNAME_HONORIFIC, $before) !== 1
                    && $this->isGivenName($word, $recognizers, count($words) === 1 && preg_match(self::GIVEN_NAME_HONORIFIC, $before) !== 1);

                $type = $types[ValueKey::name($value)] ??= $isGiven ? 'person' : 'surname';

                $added[] = new Span(
                    $offset,
                    strlen($value),
                    $type,
                    $value,
                    $reading[$offset] ?? self::PLAUSIBLE,
                    $type === 'person' ? $this->genderOf($word, $recognizers) : null,
                );
            }
        }

        return $added;
    }

    /**
     * Particles and initials stay in cleartext, as does a piece of something
     * longer («PER_1», an_identifier).
     */
    private function canBeHidden(string $text, int $offset, string $word): bool
    {
        return mb_strlen($word) > 1
            && preg_match('/^[\p{Lu}\p{Ll}\p{M}]+$/u', $word) === 1
            && ! in_array($this->fold($word), Capitals::CONNECTORS, true)
            && ($offset === 0 || $text[$offset - 1] !== '_')
            && ($text[$offset + strlen($word)] ?? '') !== '_';
    }

    /**
     * "Pérez-Reverte" is one word for the recognizers, and it has one token.
     *
     * @param array<int, string> $words
     * @param array<int, true> $covered
     */
    private function withHyphenatedParts(string $text, int $offset, string $word, array $words, array $covered): string
    {
        $value = $word;

        while (preg_match('/\G[-\x{2010}\x{2011}]/u', $text, $hyphen, 0, $offset + strlen($value)) === 1) {
            $next = $offset + strlen($value) + strlen($hyphen[0]);

            if (! isset($words[$next]) || isset($covered[$next]) || ! $this->canBeHidden($text, $next, $words[$next])) {
                break;
            }

            $value .= $hyphen[0] . $words[$next];
        }

        return $value;
    }

    /**
     * Whether the word that opens a name is a given name. The lists of given
     * names have stray surnames in them (garcia), so one that is a surname
     * too must be a common given name. A name nobody knows is taken as a
     * given name when a surname follows, and as a surname when it is alone.
     *
     * @param array<int, NameRecognizer> $recognizers
     */
    private function isGivenName(string $word, array $recognizers, bool $alone): bool
    {
        if (isset($this->list('es/names_common.php')[$this->fold($word)])) {
            return true;
        }

        foreach ($recognizers as $recognizer) {
            if ($recognizer->knowsSurname($word)) {
                return false;
            }
        }

        if (! $alone) {
            return true;
        }

        foreach ($recognizers as $recognizer) {
            if ($recognizer->knowsGivenName($word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, NameRecognizer> $recognizers
     */
    private function genderOf(string $word, array $recognizers): ?string
    {
        $genders = array_unique(array_filter(array_map(fn (NameRecognizer $recognizer) => $recognizer->gender($word), $recognizers)));

        return count($genders) === 1 ? reset($genders) : null;
    }

    /**
     * The end of the text before an offset, enough to hold an honorific.
     */
    private function before(string $text, int $offset): string
    {
        return mb_strcut($text, max(0, $offset - 12), min($offset, 12));
    }

    private function isCapitalized(string $word): bool
    {
        return preg_match('/^\p{Lu}/u', $word) === 1;
    }

    private function wordAt(string $text, int $offset): string
    {
        preg_match('/\G' . self::WORD . '/u', $text, $match, 0, $offset);

        return $match[0];
    }

    /**
     * @return array<int, array{0: string, 1: int}> each word and its offset
     */
    private function wordsIn(string $value): array
    {
        preg_match_all('/' . self::WORD . '/u', $value, $matches, PREG_OFFSET_CAPTURE);

        return $matches[0];
    }

    /**
     * The ordinary words of each language that has a list. Spanish and
     * Catalan go together: the legal texts of one quote the other.
     *
     * @param array<int, string> $languages
     * @return array<string, array<string, true>>
     */
    private function ordinaryWords(array $languages): array
    {
        if (array_intersect(['es', 'ca'], $languages) !== []) {
            array_push($languages, 'es', 'ca');
        }

        sort($languages);
        $lists = [];

        foreach (array_unique($languages) as $language) {
            $lists[$language] = $this->list("{$language}/words.php");
        }

        return array_filter($lists);
    }

    /**
     * @return array<string, true>
     */
    private function list(string $file): array
    {
        if (! isset($this->lists[$file])) {
            $path = ($this->dataPath ?? dirname(__DIR__, 2) . '/data') . '/' . $file;
            $this->lists[$file] = is_file($path) ? array_fill_keys(require $path, true) : [];
        }

        return $this->lists[$file];
    }

    private function fold(string $word): string
    {
        return Str::ascii(mb_strtolower($word));
    }
}
