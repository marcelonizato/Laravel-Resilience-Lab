<?php

namespace App\Jobs;

use App\Domain\Notifications\DeliverOrderNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delivers one notification on the notifications queue.
 */
class DeliverNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 15;

    public int $tries = 1;

    /**
     * Queue the notification identity. The job reloads current state when it runs.
     */
    public function __construct(public string $notificationId, public ?string $outboxMessageId = null)
    {
        $this->onQueue('notifications');
    }

    /**
     * Deliver the notification. A failure does not change payment or shipment state.
     */
    public function handle(DeliverOrderNotification $deliverOrderNotification): void
    {
        $deliverOrderNotification->handle($this->notificationId, $this->outboxMessageId);
    }
}
