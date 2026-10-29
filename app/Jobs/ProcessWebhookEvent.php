<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Observability\OperationContext;
use App\Outbox\PublishOutboxMessages;
use App\Webhooks\ApplyWebhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Applies one webhook on the webhooks queue.
 *
 * The queue does not retry the job. An expired lease returns the inbox row
 * to the scanner, which keeps the same external event id.
 */
class ProcessWebhookEvent implements ShouldQueue
{
    use Queueable;

    public int $timeout = 15;

    public int $tries = 1;

    /**
     * Queue the inbox identity. A lease owner is set when the scanner already claimed the row.
     */
    public function __construct(public string $webhookEventId, public ?string $leaseOwner = null)
    {
        $this->onQueue('webhooks');
    }

    /**
     * Apply the event, then publish any outbox row it stored.
     */
    public function handle(ApplyWebhook $apply, PublishOutboxMessages $publisher, OperationContext $context): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);

        if ($event !== null) {
            $context->replace([
                'event_id' => $event->external_id,
                'provider' => $event->provider,
                'attempt' => $event->attempts + 1,
            ]);
        }

        $owner = $this->leaseOwner ?? $apply->claim($this->webhookEventId);

        if ($owner === null) {
            return;
        }

        $apply->process($this->webhookEventId, $owner);
        $this->publish($publisher);
    }

    /**
     * Keep a queue outage from failing a webhook that was already applied.
     */
    private function publish(PublishOutboxMessages $publisher): void
    {
        try {
            $publisher->publish();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
