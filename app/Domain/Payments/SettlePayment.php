<?php

namespace App\Domain\Payments;

use App\Domain\Orders\OrderEventRecorder;
use App\Domain\Shipping\ShipmentState;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PaymentOperation;
use App\Models\Shipment;
use App\Outbox\OutboxState;
use App\Outbox\OutboxType;
use Illuminate\Support\Str;

/**
 * Records a terminal payment result and, on success, the shipment request.
 *
 * Callers lock the payment row first. A payment that already succeeded is left
 * unchanged so a late response cannot regress it.
 */
final class SettlePayment
{
    /**
     * Create the settlement command.
     */
    public function __construct(
        private readonly PaymentTransition $transitions,
        private readonly OrderEventRecorder $events,
    ) {}

    /**
     * Confirm the payment and store the shipment outbox event in the caller's transaction.
     */
    public function markSucceeded(PaymentOperation $locked, string $providerReference, string $message): void
    {
        if ($locked->state === PaymentState::Succeeded) {
            return;
        }

        $from = $locked->state;
        $this->transitions->assert($from, PaymentState::Succeeded);
        $locked->state = PaymentState::Succeeded;
        $locked->provider_reference = $providerReference;
        $locked->reconciliation_deadline = null;
        $locked->lease_owner = null;
        $locked->lease_expires_at = null;
        $locked->save();

        $order = $locked->order;

        if ($order === null) {
            return;
        }

        $this->events->record($order, 'payment.succeeded', $message, $from->value, PaymentState::Succeeded->value, [
            'provider_reference' => $providerReference,
        ]);
        $this->requestShipment($order);
    }

    /**
     * Record a definitive decline. Success is never moved to failed.
     */
    public function markFailed(PaymentOperation $locked, string $message): void
    {
        if ($locked->state === PaymentState::Failed || $locked->state === PaymentState::Succeeded) {
            return;
        }

        $from = $locked->state;
        $this->transitions->assert($from, PaymentState::Failed);
        $locked->state = PaymentState::Failed;
        $locked->lease_owner = null;
        $locked->lease_expires_at = null;
        $locked->save();

        $order = $locked->order;

        if ($order === null) {
            return;
        }

        $this->events->record($order, 'payment.failed', $message, $from->value, PaymentState::Failed->value);
    }

    /**
     * Record that automatic confirmation could not decide the payment.
     */
    public function markNeedsReview(PaymentOperation $locked, string $message): void
    {
        if ($locked->state === PaymentState::NeedsReview) {
            return;
        }

        $from = $locked->state;
        $this->transitions->assert($from, PaymentState::NeedsReview);
        $locked->state = PaymentState::NeedsReview;
        $locked->lease_owner = null;
        $locked->lease_expires_at = null;
        $locked->save();

        $order = $locked->order;

        if ($order === null) {
            return;
        }

        $this->events->record($order, 'payment.needs_review', $message, $from->value, PaymentState::NeedsReview->value);
    }

    /**
     * Store the shipment request in the same transaction as the successful payment.
     */
    private function requestShipment(Order $order): void
    {
        if ($order->destination_city === null || $order->destination_country_code === null) {
            return;
        }

        if ($order->shipment()->exists()) {
            return;
        }

        $shipment = Shipment::query()->create([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'state' => ShipmentState::Pending,
            'destination_city' => $order->destination_city,
            'destination_country_code' => $order->destination_country_code,
        ]);

        OutboxMessage::query()->create([
            'type' => OutboxType::ShipmentRequested,
            'version' => 1,
            'payload' => [
                'order_id' => $order->id,
                'shipment_id' => $shipment->id,
                'correlation_id' => $order->correlation_id,
            ],
            'state' => OutboxState::Pending,
        ]);

        $this->events->record($order, 'shipment.requested', 'Shipment requested.', null, ShipmentState::Pending->value);
    }
}
