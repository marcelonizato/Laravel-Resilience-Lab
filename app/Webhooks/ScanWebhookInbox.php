<?php

namespace App\Webhooks;

use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dispatches inbox rows that were not processed after a queue outage or a crash.
 *
 * Claiming uses a recoverable lease. The event is marked processed only after
 * the worker applies it.
 */
final class ScanWebhookInbox
{
    /**
     * Create the scanner.
     */
    public function __construct(
        private readonly ApplyWebhook $apply,
        private readonly Dispatcher $bus,
    ) {}

    /**
     * Dispatch ready inbox events. Returns how many jobs were queued.
     */
    public function scan(int $limit = 50): int
    {
        $this->releaseExpiredLeases();

        $ids = WebhookEvent::query()
            ->where('state', WebhookState::Pending)
            ->where(function ($query): void {
                $query->whereNull('available_at')->orWhere('available_at', '<=', now());
            })
            ->orderBy('received_at')
            ->limit($limit)
            ->pluck('id');

        $dispatched = 0;

        foreach ($ids as $id) {
            if (! is_string($id)) {
                continue;
            }

            $owner = $this->apply->claim($id);

            if ($owner === null) {
                continue;
            }

            try {
                $this->bus->dispatch(new ProcessWebhookEvent($id, $owner));
            } catch (Throwable $exception) {
                report($exception);
                $this->release($id, $owner);

                continue;
            }

            $dispatched++;
        }

        return $dispatched;
    }

    /**
     * Return leases whose worker stopped before the event was processed.
     */
    private function releaseExpiredLeases(): void
    {
        WebhookEvent::query()
            ->where('state', WebhookState::Processing)
            ->where(function ($query): void {
                $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now());
            })
            ->update([
                'state' => WebhookState::Pending->value,
                'lease_owner' => null,
                'lease_expires_at' => null,
            ]);
    }

    /**
     * Return one event to the inbox when it could not be queued.
     */
    private function release(string $eventId, string $owner): void
    {
        DB::transaction(function () use ($eventId, $owner): void {
            $event = WebhookEvent::query()->whereKey($eventId)->lockForUpdate()->first();

            if ($event === null || $event->lease_owner !== $owner || $event->state !== WebhookState::Processing) {
                return;
            }

            $event->state = WebhookState::Pending;
            $event->lease_owner = null;
            $event->lease_expires_at = null;
            $event->save();
        });
    }
}
