<?php

namespace App\Webhooks;

/**
 * HMAC-SHA256 signatures for inbound provider webhooks.
 *
 * The signed content is the delivery timestamp, a period, and the raw body
 * bytes. Comparison uses hash_equals so the check does not leak timing.
 */
final class WebhookSignature
{
    /**
     * Build the hex signature for a body and a delivery timestamp.
     */
    public function sign(string $secret, string $body, string $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Accept a signature when the timestamp is inside the tolerance and the MAC matches.
     */
    public function accepts(string $secret, string $body, ?string $timestamp, ?string $signature): bool
    {
        if ($secret === '' || $timestamp === null || $signature === null || ! ctype_digit($timestamp)) {
            return false;
        }

        $tolerance = config('resilience.webhooks.tolerance_seconds');
        $tolerance = is_numeric($tolerance) ? (int) $tolerance : 300;
        $age = abs(now()->getTimestamp() - (int) $timestamp);

        if ($age > $tolerance) {
            return false;
        }

        $expected = $this->sign($secret, $body, $timestamp);

        return hash_equals($expected, $signature);
    }
}
