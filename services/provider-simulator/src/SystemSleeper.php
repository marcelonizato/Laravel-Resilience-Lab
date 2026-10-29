<?php

namespace ProviderSimulator;

/**
 * Sleeps with the process clock. Slow mode uses this implementation.
 */
final class SystemSleeper implements Sleeper
{
    /**
     * Pause for the given number of milliseconds.
     */
    public function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        usleep($milliseconds * 1000);
    }
}
