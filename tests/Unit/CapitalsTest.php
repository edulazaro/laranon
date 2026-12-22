<?php

namespace EduLazaro\Laranon\Tests\Unit;

use EduLazaro\Laranon\NameModel\Capitals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CapitalsTest extends TestCase
{
    #[DataProvider('texts')]
    public function test_only_runs_of_words_in_capitals_are_rewritten(string $text, string $expected): void
    {
        preg_match_all('/\p{L}+|[^\s\p{L}]/u', $text, $matches, PREG_OFFSET_CAPTURE);

        $plain = ['DEMANDANTE', 'COMPARECE', 'SENTENCIA'];
        $rewritten = Capitals::rewrite($text, $matches[0], fn (string $word) => in_array($word, $plain, true));

        $this->assertSame($expected, implode(' ', array_replace(array_column($matches[0], 0), $rewritten)));
    }

    public static function texts(): array
    {
        return [
            'a heading with a name' => ['EL DEMANDANTE JUAN GARCÍA COMPARECE', 'El demandante Juan García comparece'],
            'surnames first' => ['GARCÍA LÓPEZ, JUAN', 'García López , Juan'],
            'particles' => ['MARÍA DE LA O RUIZ', 'María de la o Ruiz'],
            'an acronym alone' => ['El IVA y la AEAT', 'El IVA y la AEAT'],
            'an initial' => ['JUAN P. RUIZ GIL', 'JUAN P . Ruiz Gil'],
            'ordinary text' => ['Juan García', 'Juan García'],
        ];
    }
}
