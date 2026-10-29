<?php

namespace App\Integrations;

/**
 * Outcome of one provider HTTP call.
 *
 * The body is retained for required fields such as a provider reference.
 * Callers must not log the raw body.
 */
final class ProviderResult
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public readonly ProviderOutcome $outcome,
        public readonly ?int $httpStatus,
        public readonly int $durationMs,
        public readonly ?string $providerReference,
        public readonly ?string $message,
        public readonly array $body = [],
        public readonly ?string $retryAfter = null,
    ) {}

    /**
     * Read a non-negative amount in cents when the provider sent one.
     */
    public function amountCents(): ?int
    {
        $amount = $this->body['amount_cents'] ?? null;

        if (is_int($amount) && $amount >= 0) {
            return $amount;
        }

        return null;
    }
}
