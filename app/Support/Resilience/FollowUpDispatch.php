<?php

namespace App\Support\Resilience;

use App\Jobs\CreateShipmentJob;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\ProcessPayment;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Schedules one follow-up job.
 *
 * The sync driver ignores delays, so a coordination deferral is recorded and
 * left pending during tests. Provider retries are still dispatched, because
 * their attempt budget stops the sync driver from looping. Redis workers honor
 * the delay and are the retry owner in the running application.
 */
final class FollowUpDispatch
{
    /**
     * Create the dispatcher.
     */
    public function __construct(private readonly Dispatcher $bus) {}

    /**
     * Queue `$job` after `$delaySeconds`.
     *
     * `$providerAttempt` is true only when the provider was contacted.
     */
    public function dispatch(ProcessPayment|CreateShipmentJob|DeliverNotificationJob $job, int $delaySeconds, bool $providerAttempt): void
    {
        $delaySeconds = max(0, $delaySeconds);

        if ($delaySeconds > 0) {
            $job->delay(now()->addSeconds($delaySeconds));
        }

        if (! $providerAttempt && $delaySeconds > 0 && config('queue.default') === 'sync') {
            return;
        }

        $this->bus->dispatch($job);
    }
}
