<?php

namespace App\Support\Resilience;

use App\Integrations\ProviderResult;

/**
 * Outcome of a guarded provider call.
 *
 * A deferred result means no HTTP call was made. The delay is a queue delay,
 * not a sleep inside the worker.
 */
final class ProtectedCallResult
{
    /**
     * @param  bool  $attempted  Whether the provider was contacted.
     * @param  ProviderResult|null  $result  Provider classification when a call was made.
     * @param  string  $reason  admitted, or the coordination refusal reason.
     * @param  int  $delaySeconds  Queue delay for a follow-up attempt.
     */
    public function __construct(
        public readonly bool $attempted,
        public readonly ?ProviderResult $result,
        public readonly string $reason,
        public readonly int $delaySeconds,
    ) {}

    /**
     * Build a result for a call that was refused before HTTP.
     */
    public static function deferred(string $reason, int $delaySeconds): self
    {
        return new self(false, null, $reason, max(1, $delaySeconds));
    }

    /**
     * Build a result for a finished HTTP call.
     */
    public static function completed(ProviderResult $result, int $delaySeconds): self
    {
        return new self(true, $result, 'admitted', max(0, $delaySeconds));
    }
}
