<?php

namespace EduLazaro\Laranon\Recognizers\Pt;

use EduLazaro\Laranon\Recognizers\Es\PersonNameRecognizer as SpanishPersonNameRecognizer;

/**
 * Portuguese person names. Portuguese writes names as Spanish does, with
 * Dom and Dona among the honorifics and da, do, dos, das among the
 * particles ("João da Silva", "Maria dos Santos"). The names and surnames are
 * those of the census of Brazil (IBGE), plus the frequent ones of every other
 * language.
 */
class PersonNameRecognizer extends SpanishPersonNameRecognizer
{
    protected function grammarLanguage(): ?string
    {
        return 'pt';
    }

    protected function honorificPattern(): ?string
    {
        // Dom, Dona and D. introduce a given name (Dona Maria, D. João).
        return '/(?:\b(?i:Dom|Dona)|(?<!\p{L})D\.)\s+(' . $this->honorificName() . ')/u';
    }

    protected function surnameHonorificPattern(): ?string
    {
        // Sr., Sra., Dr., Dra., Exmo. and Exma. introduce a surname (Sr.
        // Silva) or a full name, also one that opens with a particle.
        return '/(?<!\p{L})(?i:Srta|Sra|Sr|Dra|Dr|Exmo|Exma)\.?\s+((?:(?i:' . self::PARTICLES . ')\s+)?' . $this->honorificName() . ')/u';
    }

    /**
     * Portuguese particles and honorifics are never name words, in any case,
     * and neither is São, which opens places (São Paulo, São Tomé).
     *
     * @return array<int, string>
     */
    protected function articleBlocklist(): array
    {
        return [...parent::articleBlocklist(), 'da', 'das', 'do', 'dos', 'dom', 'dona', 'exmo', 'exma', 'sao'];
    }

    /**
     * Words that open places and common phrases: "Rio Grande", "Nova Iorque",
     * "Segunda Guerra Mundial", "América do Sul".
     *
     * @return array<int, string>
     */
    protected function neverOpens(): array
    {
        return [
            'africa', 'america', 'angra', 'arabia', 'asia', 'brasil', 'cem', 'china', 'franca', 'guerra',
            'inglaterra', 'irlanda', 'mar', 'monte', 'nao', 'nova', 'novo', 'padre', 'pedra', 'portugal', 'rio',
            'segunda', 'segundo', 'sul', 'terra', 'uma',
        ];
    }

    protected function ambiguousNamesFile(): ?string
    {
        return 'pt/names_ambiguous.php';
    }

    /**
     * The Portuguese list together with the Spanish one.
     *
     * @return array<string, true>
     */
    protected function ambiguousNames(): array
    {
        return $this->ambiguousNames ??= $this->loadNames('es/names_ambiguous.php') + $this->loadNames('pt/names_ambiguous.php');
    }

    protected function firstNamesFile(): string
    {
        return 'pt/names.php';
    }

    protected function lastNamesFile(): ?string
    {
        return 'pt/surnames.php';
    }

    /**
     * The Spanish surnames apply too: a Portuguese text can name a Spanish party.
     *
     * @return array<string, true>
     */
    protected function lastNames(): array
    {
        return $this->lastNames ??= $this->loadNames('pt/surnames.php') + $this->loadNames('es/surnames.php');
    }

    protected function commonNamesFile(): ?string
    {
        return 'pt/names_common.php';
    }

    /**
     * The Spanish common names too: they hold the ones of Portugal that are
     * rare in Brazil (Nuno, Vasco, Duarte).
     *
     * @return array<string, true>
     */
    protected function commonNames(): array
    {
        return $this->commonNames ??= $this->loadNames('pt/names_common.php') + $this->loadNames('es/names_common.php');
    }

    protected function gendersFile(): ?string
    {
        return 'pt/names_gender.php';
    }
}
