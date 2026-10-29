<?php

namespace App\Domain\Orders;

/**
 * The HTTP result of an idempotent command, including a replay of the original response.
 */
final class IdempotentResponse
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        public readonly bool $replayed,
    ) {}
}
