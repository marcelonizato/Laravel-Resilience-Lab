<?php

namespace App\Support\Resilience;

/**
 * A non-blocking acquisition of a Redis slot.
 */
final class HeldSlot
{
    /**
     * @param  bool  $acquired  Whether the caller owns the slot.
     * @param  int  $retryAfterSeconds  Delay hint when the slot was refused.
     * @param  string  $token  Ownership token. Empty when the slot was refused.
     */
    public function __construct(
        public readonly bool $acquired,
        public readonly int $retryAfterSeconds,
        public readonly string $token = '',
    ) {}
}
