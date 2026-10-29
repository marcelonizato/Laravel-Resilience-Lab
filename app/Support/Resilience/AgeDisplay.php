<?php

namespace App\Support\Resilience;

/**
 * Short English age for a stored quote.
 */
final class AgeDisplay
{
    /**
     * Describe a non-negative age in seconds.
     */
    public function english(int $seconds): string
    {
        $seconds = max(0, $seconds);

        if ($seconds < 60) {
            return $seconds === 1 ? '1 second' : $seconds.' seconds';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return $minutes === 1 ? '1 minute' : $minutes.' minutes';
        }

        $hours = intdiv($minutes, 60);

        return $hours === 1 ? '1 hour' : $hours.' hours';
    }
}
