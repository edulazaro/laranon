<?php

namespace EduLazaro\Laranon\Recognizers\De;

use EduLazaro\Laranon\Recognizers\NameRecognizer;

/**
 * German person names. German capitalizes every noun, so after the given
 * name only known surnames are taken into the name, or any word right after
 * a particle, since a particle only comes before a surname: "Peter Müller"
 * and "Ursula von der Leyen" yes, "Peter Geld" in "hat Peter Geld bekommen"
 * no. No census of German names is open, so the names and surnames are those
 * of the people of Germany and Austria in Wikidata and of the residents of
 * Zurich, plus the frequent ones of every other language.
 */
class PersonNameRecognizer extends NameRecognizer
{
    protected function grammarLanguage(): ?string
    {
        return 'de';
    }

    protected function surnameHonorificPattern(): ?string
    {
        // Herr, Frau, Hr. and Fr., with the academic titles that follow them
        // (Frau Dr. Angela Merkel), or Dr. and Prof. alone, introduce a
        // surname (Herr Müller) or a full name, also one that opens with a
        // particle (Frau von der Leyen).
        return '/(?<![\p{L}\p{N}])(?:(?:Herrn?|Frau|Hr\.|Fr\.)\s+(?:(?:Dr|Prof)\.\s+)*|(?:Dr|Prof)\.\s+)'
            . '((?:(?:' . self::PARTICLES . ')\s+)?' . $this->name(0) . ')/u';
    }

    protected function namePattern(): string
    {
        return '/(?<![\p{L}\p{N}])' . $this->name(1) . '(?![\p{L}\p{N}])/u';
    }

    /**
     * A name word followed by at least $more (and up to 3) more, joined by
     * spaces, particles (von der Leyen) or initials.
     */
    protected function name(int $more): string
    {
        $next = '(?:' . self::NAME_WORD . '|' . self::PREFIXED_WORD . ')';

        return self::NAME_WORD . '(?:\s+(?:' . self::PARTICLES . ')\s+' . $next . '|\s+' . self::INITIAL . '(?:\s+' . self::INITIAL . ')*\s+' . $next . '|\s+' . $next . '){' . $more . ',3}';
    }

    /**
     * The name ends at the first capitalized word that is neither a known
     * surname nor right after a particle: a German noun.
     */
    protected function resolveCandidate(string $value, int $offset): array
    {
        preg_match_all('/\S+/u', $value, $matches, PREG_OFFSET_CAPTURE);
        $tokens = $matches[0];

        if ($tokens === []) {
            return [];
        }

        $end = strlen($tokens[0][0]);
        $afterParticle = false;

        foreach (array_slice($tokens, 1) as [$word, $relative]) {
            if (preg_match('/^\p{Ll}/u', $word) === 1) {
                $afterParticle = true;

                continue;
            }

            if (! $afterParticle && ! $this->isSurname($word)) {
                break;
            }

            $end = $relative + strlen($word);
            $afterParticle = false;
        }

        return parent::resolveCandidate(substr($value, 0, $end), $offset);
    }

    /**
     * Herr, Frau, and "Von" with a capital, which opens a sentence ("Von den
     * Vorschriften"), are never name words.
     *
     * @return array<int, string>
     */
    protected function articleBlocklist(): array
    {
        return [...parent::articleBlocklist(), 'herr', 'herrn', 'frau', 'von', 'vom'];
    }

    /**
     * Nouns, titles and months: "Art der Sache", "Tod des Opfers", "König
     * Ludwig", "Mai".
     *
     * @return array<int, string>
     */
    protected function neverOpens(): array
    {
        return [
            'art', 'boden', 'kraft', 'land', 'lander', 'mio', 'nur', 'tod', 'ware', 'waren',
            'graf', 'grafin', 'herzog', 'kaiser', 'kaiserin', 'kardinal', 'konig', 'konigin', 'papst', 'prinz',
            'prinzessin', 'januar', 'februar', 'april', 'mai', 'juni', 'juli',
        ];
    }

    protected function firstNamesFile(): string
    {
        return 'de/names.php';
    }

    protected function lastNamesFile(): ?string
    {
        return 'de/surnames.php';
    }

    /**
     * The Spanish surnames apply too: a German text can name a Spanish party.
     *
     * @return array<string, true>
     */
    protected function lastNames(): array
    {
        return $this->lastNames ??= $this->loadNames('de/surnames.php') + $this->loadNames('es/surnames.php');
    }

    protected function ambiguousNamesFile(): ?string
    {
        return 'de/names_ambiguous.php';
    }

    protected function gendersFile(): ?string
    {
        return 'de/names_gender.php';
    }
}
