<?php

namespace App\Support\Resilience;

/**
 * Jitter source backed by random_int.
 */
final class PhpRandomInteger implements RandomInteger
{
    /**
     * Return an integer from `$min` through `$max`, inclusive.
     */
    public function between(int $min, int $max): int
    {
        if ($min >= $max) {
            return $min;
        }

        return random_int($min, $max);
    }
}
