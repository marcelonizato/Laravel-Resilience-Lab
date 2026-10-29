<?php

namespace App\Support\Resilience;

/**
 * Exponential delay for a follow-up attempt.
 *
 * The queue delay is the retry owner for transient provider failures.
 * RetryDelay adds bounded jitter and honors a provider Retry-After value.
 */
final class ExponentialBackoff
{
    /**
     * Seconds to wait before attempt number `$attempt`, starting at 1.
     */
    public function seconds(int $attempt): int
    {
        $attempt = max(1, $attempt);

        return min(30, 2 ** ($attempt - 1));
    }
}
