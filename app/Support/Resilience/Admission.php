<?php

namespace App\Support\Resilience;

/**
 * Permission to call one provider, including the slots that must be released.
 */
final class Admission
{
    /**
     * @param  bool  $allowed  Whether the HTTP call may start.
     * @param  string  $reason  admitted, circuit_open, rate_limited, concurrency_limited, or coordination_unavailable.
     * @param  int  $retryAfterSeconds  Delay used when the call is refused.
     * @param  bool  $probe  Whether this admission is the half-open probe.
     * @param  string  $probeToken  Token that must match to close or reopen the circuit.
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly string $provider,
        public readonly string $operation,
        public readonly string $reason,
        public readonly int $retryAfterSeconds,
        public readonly bool $probe,
        public readonly string $probeToken,
        public readonly ?HeldSlot $semaphore,
    ) {}

    /**
     * Build a refusal that holds no semaphore slot.
     */
    public static function denied(string $provider, string $operation, string $reason, int $retryAfterSeconds): self
    {
        return new self(
            allowed: false,
            provider: $provider,
            operation: $operation,
            reason: $reason,
            retryAfterSeconds: max(1, $retryAfterSeconds),
            probe: false,
            probeToken: '',
            semaphore: null,
        );
    }
}
