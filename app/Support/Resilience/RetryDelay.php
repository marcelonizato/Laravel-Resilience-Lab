<?php

namespace App\Support\Resilience;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Delay before the next provider attempt.
 *
 * A usable Retry-After value, in seconds or HTTP-date, replaces the exponential
 * delay. Both forms are clamped to the configured bounds. Invalid header values
 * fall back to exponential backoff plus bounded jitter. The queue is the only
 * retry owner; this class does not sleep.
 */
final class RetryDelay
{
    /**
     * Create the delay calculator.
     */
    public function __construct(
        private readonly ExponentialBackoff $backoff,
        private readonly RandomInteger $random,
    ) {}

    /**
     * Seconds to wait before attempt number `$attempt`, starting at 1.
     *
     * `$now` is the current unix time and exists so tests can parse HTTP dates
     * without waiting.
     */
    public function seconds(int $attempt, ?string $retryAfter = null, ?int $now = null): int
    {
        $now ??= time();

        if ($retryAfter !== null && trim($retryAfter) !== '') {
            $parsed = $this->parseRetryAfter(trim($retryAfter), $now);

            if ($parsed !== null) {
                return $this->bound($parsed);
            }
        }

        $base = $this->backoff->seconds($attempt);
        $span = (int) floor($base * $this->jitterRatio());
        $jitter = $span > 0 ? $this->random->between(0, $span) : 0;

        return $this->bound($base + $jitter);
    }

    /**
     * Read a delay in seconds from a Retry-After header.
     *
     * A date in the past is returned as a negative number so the caller can
     * clamp it to the minimum delay. Unrecognized text returns null.
     */
    private function parseRetryAfter(string $value, int $now): ?int
    {
        if (preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::RFC7231, $value);

        if ($date === false) {
            $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s T', $value);
        }

        if ($date === false) {
            return null;
        }

        return $date->getTimestamp() - $now;
    }

    /**
     * Clamp a delay to the documented minimum and maximum.
     */
    private function bound(int $seconds): int
    {
        return max($this->minimum(), min($this->maximum(), $seconds));
    }

    private function minimum(): int
    {
        $value = config('resilience.coordination.retry.min_seconds');

        return is_numeric($value) ? (int) $value : 1;
    }

    private function maximum(): int
    {
        $value = config('resilience.coordination.retry.max_seconds');

        return is_numeric($value) ? (int) $value : 120;
    }

    private function jitterRatio(): float
    {
        $value = config('resilience.coordination.retry.jitter_ratio');

        return is_numeric($value) ? (float) $value : 0.25;
    }
}
