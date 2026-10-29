<?php

namespace App\Jobs;

use App\Domain\Payments\ChargePayment;
use App\Outbox\PublishOutboxMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Charges one payment on the payments queue.
 *
 * The HTTP timeout is 3 seconds by default. This job timeout stays below the
 * Redis retry_after of 90 seconds. The queue does not add a second retry layer.
 */
class ProcessPayment implements ShouldQueue
{
    use Queueable;

    public int $timeout = 15;

    public int $tries = 1;

    /**
     * Queue the payment identity. The job reloads current state when it runs.
     */
    public function __construct(public string $paymentOperationId, public ?string $outboxMessageId = null)
    {
        $this->onQueue('payments');
    }

    /**
     * Charge the payment, then publish any outbox event that the charge stored.
     */
    public function handle(ChargePayment $chargePayment, PublishOutboxMessages $publisher): void
    {
        $chargePayment->handle($this->paymentOperationId, $this->outboxMessageId);
        $this->publish($publisher);
    }

    /**
     * Keep a queue outage from failing a payment that was already recorded.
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
