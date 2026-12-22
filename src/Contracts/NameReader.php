<?php

namespace EduLazaro\Laranon\Contracts;

/**
 * Tells how likely each word of a text is to belong to a person's name, from
 * the sentence it is in.
 */
interface NameReader
{
    /**
     * @param array<int, string> $words the words and signs of a text, in order
     * @param array<int, true> $breaks positions of the ones that end a sentence or a line
     * @return array<int, float> position => probability, from 0 to 1
     */
    public function read(array $words, array $breaks): array;
}
