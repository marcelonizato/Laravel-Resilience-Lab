<?php

namespace App\Support\Resilience;

/**
 * Result of asking a circuit whether one call may leave the process.
 */
final class CircuitPermit
{
    /**
     * @param  bool  $allowed  Whether this caller may perform the HTTP call.
     * @param  bool  $probe  Whether this call is the single half-open probe.
     * @param  string  $token  Probe ownership token. Empty when the circuit is closed.
     * @param  int  $retryAfterSeconds  Delay hint when the call is refused.
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly bool $probe,
        public readonly string $token,
        public readonly int $retryAfterSeconds,
    ) {}
}
