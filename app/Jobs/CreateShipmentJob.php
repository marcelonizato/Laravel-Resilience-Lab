<?php

namespace App\Jobs;

use App\Domain\Shipping\CreateShipment;
use App\Outbox\PublishOutboxMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Creates one shipment on the shipping queue.
 */
class CreateShipmentJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 15;

    public int $tries = 1;

    /**
     * Queue the shipment identity. The job reloads current state when it runs.
     */
    public function __construct(public string $shipmentId, public ?string $outboxMessageId = null)
    {
        $this->onQueue('shipping');
    }

    /**
     * Create the shipment, then publish any notification event it stored.
     */
    public function handle(CreateShipment $createShipment, PublishOutboxMessages $publisher): void
    {
        $createShipment->handle($this->shipmentId, $this->outboxMessageId);
        $this->publish($publisher);
    }

    /**
     * Keep a queue outage from failing a shipment that was already recorded.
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
