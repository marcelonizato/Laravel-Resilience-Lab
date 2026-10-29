<?php

namespace App\Support\Resilience;

/**
 * Redis key names for circuits, semaphores, and outbound rate limits.
 *
 * The application prefix is included so tests can isolate their keys.
 */
final class CoordinationKeys
{
    /**
     * Key for one provider operation circuit.
     */
    public function circuit(string $provider, string $operation): string
    {
        return $this->prefix().'circuit:'.$provider.':'.$operation;
    }

    /**
     * Key for one provider's concurrent-call semaphore.
     */
    public function semaphore(string $provider): string
    {
        return $this->prefix().'semaphore:'.$provider;
    }

    /**
     * Key for one provider's calls-per-minute window.
     */
    public function rate(string $provider): string
    {
        return $this->prefix().'rate:'.$provider;
    }

    private function prefix(): string
    {
        $prefix = config('resilience.coordination.prefix');

        return is_string($prefix) && $prefix !== '' ? $prefix : 'resilience:';
    }
}
