<?php

namespace App\Support\Resilience;

use App\Integrations\ProviderResult;
use Throwable;

/**
 * Admits one provider call through the circuit, semaphore, and rate limit.
 *
 * A refusal holds nothing. A Redis failure refuses the call so workers do not
 * stampede a provider without coordination. The caller reschedules that work
 * and does not count it as a provider attempt.
 */
final class IntegrationGuard
{
    /**
     * Create the guard.
     */
    public function __construct(
        private readonly CircuitBreaker $circuit,
        private readonly DistributedSemaphore $semaphore,
        private readonly OutboundRateLimit $rateLimit,
    ) {}

    /**
     * Reserve the right to call a provider, or explain the refusal.
     */
    public function acquire(string $provider, string $operation, ?int $now = null): Admission
    {
        $held = null;
        $permit = null;

        try {
            $permit = $this->circuit->admit($provider, $operation, $now);

            if (! $permit->allowed) {
                return Admission::denied($provider, $operation, 'circuit_open', $permit->retryAfterSeconds);
            }

            $held = $this->semaphore->acquire($provider, $now);

            if (! $held->acquired) {
                $this->circuit->releaseProbe($provider, $operation, $permit->probe, $permit->token, $now);

                return Admission::denied($provider, $operation, 'concurrency_limited', $held->retryAfterSeconds);
            }

            $rate = $this->rateLimit->acquire($provider);

            if (! $rate->acquired) {
                $this->semaphore->release($provider, $held);
                $this->circuit->releaseProbe($provider, $operation, $permit->probe, $permit->token, $now);

                return Admission::denied($provider, $operation, 'rate_limited', $rate->retryAfterSeconds);
            }

            return new Admission(
                allowed: true,
                provider: $provider,
                operation: $operation,
                reason: 'admitted',
                retryAfterSeconds: 0,
                probe: $permit->probe,
                probeToken: $permit->token,
                semaphore: $held,
            );
        } catch (Throwable $exception) {
            report($exception);

            if ($held instanceof HeldSlot && $held->acquired) {
                try {
                    $this->semaphore->release($provider, $held);
                } catch (Throwable $releaseException) {
                    report($releaseException);
                }
            }

            if ($permit instanceof CircuitPermit) {
                try {
                    $this->circuit->releaseProbe($provider, $operation, $permit->probe, $permit->token, $now);
                } catch (Throwable $releaseException) {
                    report($releaseException);
                }
            }

            return Admission::denied($provider, $operation, 'coordination_unavailable', 5);
        }
    }

    /**
     * Return the semaphore slot. A release error must not hide the provider result.
     */
    public function release(Admission $admission): void
    {
        if (! $admission->semaphore instanceof HeldSlot) {
            return;
        }

        try {
            $this->semaphore->release($admission->provider, $admission->semaphore);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Update the circuit from a completed provider call.
     *
     * `$now` is a unix timestamp. Tests pass the same clock they used to admit the call.
     */
    public function observe(Admission $admission, ProviderResult $result, ?int $now = null): void
    {
        try {
            $this->circuit->record($admission, $result, $now);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
