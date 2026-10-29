<?php

namespace App\Domain\Operations;

use App\Domain\Notifications\NotificationState;
use App\Domain\Notifications\NotificationTransition;
use App\Domain\Orders\OrderEventRecorder;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\PaymentTransition;
use App\Domain\Shipping\ShipmentState;
use App\Domain\Shipping\ShipmentTransition;
use App\Jobs\CreateShipmentJob;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\ProcessPayment;
use App\Models\OrderNotification;
use App\Models\PaymentOperation;
use App\Models\Shipment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Queues an exhausted operation again without changing its provider identity.
 *
 * The idempotency key stays the same, so the provider still sees one operation.
 * The local attempt budget is reset because the previous budget was already spent.
 * Succeeded, created, and sent operations cannot be dispatched again.
 */
final class RedispatchOperation
{
    /**
     * Create the redispatch command.
     */
    public function __construct(
        private readonly PaymentTransition $payments,
        private readonly ShipmentTransition $shipments,
        private readonly NotificationTransition $notifications,
        private readonly OrderEventRecorder $events,
    ) {}

    /**
     * Redispatch a payment, shipment, or notification by its id.
     */
    public function redispatch(string $operation, string $id): void
    {
        match ($operation) {
            'payment' => $this->payment($id),
            'shipment' => $this->shipment($id),
            'notification' => $this->notification($id),
            default => throw new InvalidArgumentException('The operation must be payment, shipment, or notification.'),
        };
    }

    /**
     * Return a payment that needs review to pending and queue the same charge key.
     */
    private function payment(string $id): void
    {
        $ready = false;

        DB::transaction(function () use ($id, &$ready): void {
            $locked = PaymentOperation::query()->with('order')->whereKey($id)->lockForUpdate()->first();

            if ($locked === null || $locked->order === null || $locked->state !== PaymentState::NeedsReview) {
                throw new InvalidArgumentException('Only a payment that needs review can be dispatched again.');
            }

            $this->payments->assert($locked->state, PaymentState::Pending);
            $key = $locked->idempotency_key;
            $locked->state = PaymentState::Pending;
            $locked->attempt_count = 0;
            $locked->lease_owner = null;
            $locked->lease_expires_at = null;
            $locked->save();
            $this->events->record(
                $locked->order,
                'payment.retry_scheduled',
                'The payment was queued again with the same provider identity.',
                PaymentState::NeedsReview->value,
                PaymentState::Pending->value,
                ['idempotency_key' => $key],
            );
            $ready = true;
        });

        if ($ready) {
            dispatch(new ProcessPayment($id));
        }
    }

    /**
     * Return a shipment that needs review to pending and queue the same shipment key.
     */
    private function shipment(string $id): void
    {
        $ready = false;

        DB::transaction(function () use ($id, &$ready): void {
            $locked = Shipment::query()->with('order')->whereKey($id)->lockForUpdate()->first();

            if ($locked === null || $locked->order === null || $locked->state !== ShipmentState::NeedsReview) {
                throw new InvalidArgumentException('Only a shipment that needs review can be dispatched again.');
            }

            $this->shipments->assert($locked->state, ShipmentState::Pending);
            $key = $locked->idempotency_key;
            $locked->state = ShipmentState::Pending;
            $locked->attempt_count = 0;
            $locked->lease_owner = null;
            $locked->lease_expires_at = null;
            $locked->save();
            $this->events->record(
                $locked->order,
                'shipment.delayed',
                'The shipment was queued again with the same provider identity.',
                ShipmentState::NeedsReview->value,
                ShipmentState::Pending->value,
                ['idempotency_key' => $key],
            );
            $ready = true;
        });

        if ($ready) {
            dispatch(new CreateShipmentJob($id));
        }
    }

    /**
     * Return a failed notification to pending and queue the same notification key.
     */
    private function notification(string $id): void
    {
        $ready = false;

        DB::transaction(function () use ($id, &$ready): void {
            $locked = OrderNotification::query()->with('order')->whereKey($id)->lockForUpdate()->first();

            if ($locked === null || $locked->order === null || $locked->state !== NotificationState::Failed) {
                throw new InvalidArgumentException('Only a notification that was not delivered can be dispatched again.');
            }

            $this->notifications->assert($locked->state, NotificationState::Pending);
            $key = $locked->idempotency_key;
            $locked->state = NotificationState::Pending;
            $locked->attempt_count = 0;
            $locked->lease_owner = null;
            $locked->lease_expires_at = null;
            $locked->save();
            $this->events->record(
                $locked->order,
                'notification.retry_scheduled',
                'The notification was queued again with the same provider identity. Payment and shipment were not changed.',
                NotificationState::Failed->value,
                NotificationState::Pending->value,
                ['idempotency_key' => $key],
            );
            $ready = true;
        });

        if ($ready) {
            dispatch(new DeliverNotificationJob($id));
        }
    }
}
