<?php

namespace EduLazaro\Laranon\Tests\Fakes;

use EduLazaro\Laranon\Contracts\NameReader;

/**
 * Says of each word what the test says, and 0 of the rest.
 */
class FakeNameReader implements NameReader
{
    /** @var array<int, array<int, string>> the words of each text read */
    public array $texts = [];

    /**
     * @param array<string, float> $probabilities
     */
    public function __construct(public array $probabilities = [])
    {
    }

    public function read(array $words, array $breaks): array
    {
        $this->texts[] = $words;

        return array_map(fn (string $word) => $this->probabilities[$word] ?? 0.0, $words);
    }
}
