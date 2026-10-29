<?php

namespace App\Support\Resilience;

/**
 * Source of bounded random integers used for retry jitter.
 */
interface RandomInteger
{
    /**
     * Return an integer from `$min` through `$max`, inclusive.
     */
    public function between(int $min, int $max): int;
}
