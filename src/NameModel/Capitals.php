<?php

namespace EduLazaro\Laranon\NameModel;

/**
 * Rewrites text in capitals for the name model, which was trained on ordinary
 * text and hardly sees names in capitals: "EL DEMANDANTE JUAN GARCÍA" is read
 * as "El demandante Juan García". Only the model reads the copy.
 */
final class Capitals
{
    /** Words that go in lowercase inside a name or a heading. */
    public const CONNECTORS = [
        'de', 'del', 'la', 'las', 'los', 'el', 'y', 'i', 'e', 'o', 'u', 'a', 'al', 'en', 'con', 'por', 'para', 'que',
        'su', 'un', 'una', 'els', 'les', 'amb', 'per', 'dels', 'd', 'l', 's',
    ];

    /** What may stand between two words of one run: spaces, a comma ("GARCÍA LÓPEZ, JUAN"), a hyphen, an apostrophe. */
    private const JOINT = '/^(?:,?[ \t]{1,3}|,|\s?[-\x{2010}\x{2011}\'’·ªº]\s?)$/u';

    /**
     * How the model should read the words in capitals that are part of a run
     * of two or more. One alone is left: it is mostly an acronym.
     *
     * @param array<int, array{0: string, 1: int}> $words each word or sign of the text, and its offset
     * @param callable(string): bool $isPlain whether a word is an ordinary one and nobody's name
     * @return array<int, string> position in $words => the word as the model should read it
     */
    public static function rewrite(string $text, array $words, callable $isPlain): array
    {
        $rewritten = [];

        foreach (self::runs($text, $words) as $run) {
            if (count(array_filter($run, fn (int $i) => mb_strlen($words[$i][0]) > 1)) < 2) {
                continue;
            }

            foreach ($run as $order => $i) {
                $word = $words[$i][0];
                $connector = in_array(mb_strtolower($word), self::CONNECTORS, true);

                if (mb_strlen($word) === 1 && ! $connector) {
                    continue;
                }

                $rewritten[$i] = $order > 0 && ($connector || $isPlain($word))
                    ? mb_strtolower($word)
                    : mb_convert_case($word, MB_CASE_TITLE);
            }
        }

        return $rewritten;
    }

    /**
     * @param array<int, array{0: string, 1: int}> $words
     * @return array<int, array<int, int>> the positions of each run of words in capitals
     */
    private static function runs(string $text, array $words): array
    {
        $runs = [];
        $run = [];
        $end = 0;

        foreach ($words as $i => [$word, $offset]) {
            if (preg_match('/^\p{Lu}+$/u', $word) === 1) {
                if ($run !== [] && preg_match(self::JOINT, substr($text, $end, $offset - $end)) !== 1) {
                    $runs[] = $run;
                    $run = [];
                }

                $run[] = $i;
                $end = $offset + strlen($word);
            } elseif ($run !== [] && preg_match('/^[-,\x{2010}\x{2011}\'’·ªº]$/u', $word) !== 1) {
                $runs[] = $run;
                $run = [];
            }
        }

        return $run === [] ? $runs : [...$runs, $run];
    }
}
