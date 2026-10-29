<?php

namespace App\Support\Resilience;

/**
 * English timeline text for a call that was not sent.
 */
final class DeferralMessage
{
    /**
     * Explain why the provider was not called.
     */
    public function for(string $reason): string
    {
        return match ($reason) {
            'circuit_open' => 'The provider circuit is open. Another attempt was scheduled without calling the provider.',
            'rate_limited' => 'The outbound rate limit was reached. Another attempt was scheduled without calling the provider.',
            'concurrency_limited' => 'The provider concurrency limit was reached. Another attempt was scheduled without calling the provider.',
            default => 'Provider coordination was unavailable. Another attempt was scheduled without calling the provider.',
        };
    }
}
