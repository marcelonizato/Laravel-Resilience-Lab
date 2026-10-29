<?php

namespace App\Support\Resilience;

use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use Throwable;

/**
 * Runs one provider call behind the integration guard.
 *
 * The semaphore is released in a finally block. Coordination refusals and
 * provider 429 responses do not sleep; the caller schedules the next attempt.
 */
final class ProtectedProviderCall
{
    /**
     * Create the guarded caller.
     */
    public function __construct(
        private readonly IntegrationGuard $guard,
        private readonly RetryDelay $retryDelay,
    ) {}

    /**
     * Call the provider when coordination allows it.
     *
     * `$nextAttempt` starts at 1 and is used only to size backoff. It is not
     * incremented for a call that never left this process.
     *
     * @param  callable(): ProviderResult  $call
     */
    public function execute(string $provider, string $operation, int $nextAttempt, callable $call): ProtectedCallResult
    {
        $admission = $this->guard->acquire($provider, $operation);

        if (! $admission->allowed) {
            return ProtectedCallResult::deferred($admission->reason, $admission->retryAfterSeconds);
        }

        try {
            try {
                $result = $call();
            } catch (Throwable $exception) {
                report($exception);
                $result = new ProviderResult(
                    outcome: ProviderOutcome::Unknown,
                    httpStatus: null,
                    durationMs: 0,
                    providerReference: null,
                    message: 'The provider call failed before a response was recorded.',
                );
            }

            $this->guard->observe($admission, $result);
        } finally {
            $this->guard->release($admission);
        }

        $delay = 0;

        if (
            $result->httpStatus === 429
            || $result->outcome === ProviderOutcome::Transient
            || $result->outcome === ProviderOutcome::Unknown
        ) {
            $header = $result->httpStatus === 429 ? $result->retryAfter : null;
            $delay = $this->retryDelay->seconds($nextAttempt, $header);
        }

        return ProtectedCallResult::completed($result, $delay);
    }
}
