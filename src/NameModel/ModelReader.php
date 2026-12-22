<?php

namespace EduLazaro\Laranon\NameModel;

use EduLazaro\Laranon\Contracts\NameReader;
use FFI\Exception as FfiException;
use RuntimeException;

/**
 * Reads a text with the name model: a small neural network (DistilBERT) that
 * was trained on news in ten languages to tell people, places and
 * organizations apart. It loads on the first text and stays loaded for the
 * life of the process, taking about 250 MB.
 */
final class ModelReader implements NameReader
{
    /** Pieces read at once. The model takes 512, and a word has 100 at most. */
    private const WINDOW = 300;

    private const LONGEST_WORD = 100;

    private const THREADS = 2;

    /** The model scores nine labels per piece. These two are a person's name. */
    private const LABELS = 9;

    private const FIRST_OF_PERSON = 3;

    private const REST_OF_PERSON = 4;

    /**
     * One per model file and process, so that a new container (Octane, tests)
     * does not load it again.
     *
     * @var array<string, array{session: OnnxSession, vocabulary: array<string, int>}>
     */
    private static array $loaded = [];

    public function __construct(private readonly ModelFiles $files)
    {
    }

    public function read(array $words, array $breaks): array
    {
        $probabilities = [];
        $window = [];
        $length = 0;
        $end = 0;

        // A window ends where a sentence does, if one ended in it: a name cut
        // in two is read worse.
        foreach ($words as $position => $word) {
            $window[$position] = $this->pieces($word);
            $length += count($window[$position]);

            if (isset($breaks[$position])) {
                $end = count($window);
            }

            if ($length >= self::WINDOW) {
                $probabilities += $this->readWindow(array_slice($window, 0, $end ?: null, true));
                $window = $end > 0 ? array_slice($window, $end, null, true) : [];
                $length = array_sum(array_map('count', $window));
                $end = 0;
            }
        }

        return $window === [] ? $probabilities : $probabilities + $this->readWindow($window);
    }

    /**
     * @param array<int, array<int, int>> $window position => the pieces of the word
     * @return array<int, float>
     */
    private function readWindow(array $window): array
    {
        ['session' => $session, 'vocabulary' => $vocabulary] = $this->load();

        $scores = $session->logits([$vocabulary['[CLS]'], ...array_merge(...$window), $vocabulary['[SEP]']]);
        $probabilities = [];
        $piece = 1;

        foreach ($window as $position => $pieces) {
            $person = 0.0;

            foreach ($pieces as $ignored) {
                $labels = array_slice($scores, $piece++ * self::LABELS, self::LABELS);
                $highest = max($labels);
                $weights = array_map(fn (float $score) => exp($score - $highest), $labels);
                $person += ($weights[self::FIRST_OF_PERSON] + $weights[self::REST_OF_PERSON]) / array_sum($weights);
            }

            $probabilities[$position] = $person / count($pieces);
        }

        return $probabilities;
    }

    /**
     * The pieces of a word the model knows (WordPiece): the longest one that
     * starts it, then the longest one that goes on, and so on.
     *
     * @return array<int, int>
     */
    private function pieces(string $word): array
    {
        $vocabulary = $this->load()['vocabulary'];

        if (isset($vocabulary[$word])) {
            return [$vocabulary[$word]];
        }

        $letters = mb_str_split($word);
        $count = count($letters);
        $pieces = [];

        for ($start = 0; $start < $count && $count <= self::LONGEST_WORD; $start = $end) {
            for ($end = $count; $end > $start; $end--) {
                $piece = ($start > 0 ? '##' : '') . implode('', array_slice($letters, $start, $end - $start));

                if (isset($vocabulary[$piece])) {
                    $pieces[] = $vocabulary[$piece];

                    continue 2;
                }
            }

            break;
        }

        return $count <= self::LONGEST_WORD && $start === $count ? $pieces : [$vocabulary['[UNK]']];
    }

    /**
     * @return array{session: OnnxSession, vocabulary: array<string, int>}
     */
    private function load(): array
    {
        $model = $this->files->model();

        if (isset(self::$loaded[$model])) {
            return self::$loaded[$model];
        }

        if (! extension_loaded('ffi')) {
            throw new RuntimeException('The laranon name model needs the FFI extension of PHP, which is not loaded.');
        }

        if (! $this->files->installed()) {
            throw new RuntimeException('The laranon name model is not installed. Run "php artisan laranon:install-model".');
        }

        try {
            $session = new OnnxSession($this->files->library(), $model, self::THREADS);
        } catch (FfiException $e) {
            throw new RuntimeException("The laranon name model cannot be loaded: {$e->getMessage()}", previous: $e);
        }

        return self::$loaded[$model] = [
            'session' => $session,
            'vocabulary' => array_flip(file($this->files->vocabulary(), FILE_IGNORE_NEW_LINES)),
        ];
    }
}
