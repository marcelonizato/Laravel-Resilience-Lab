<?php

namespace App\Domain\Orders;

use App\Domain\Notifications\NotificationState;
use App\Domain\Payments\PaymentState;
use App\Domain\Shipping\ShipmentState;
use App\Models\IntegrationAttempt;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Support\Money;
use App\Support\UtcTimestamp;

/**
 * Builds the English order documents returned to the interface and the API.
 */
final class OrderPresenter
{
    /**
     * Summarize an order for a list.
     *
     * @return array<string, mixed>
     */
    public function summary(Order $order): array
    {
        return [
            'id' => $order->id,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'progress_label' => $this->progressLabel($order),
            'total_cents' => $order->total_cents,
            'currency' => $order->currency,
            'total_display' => Money::format($order->total_cents, $order->currency),
            'payment_state' => $order->payment?->state->value,
            'payment_label' => $order->payment?->state->label(),
            'shipment_state' => $order->shipment?->state->value,
            'shipment_label' => $order->shipment?->state->label(),
            'placed_at' => UtcTimestamp::iso($order->created_at),
            'placed_at_display' => UtcTimestamp::display($order->created_at),
        ];
    }

    /**
     * Describe an order, its operations, attempts, and timeline.
     *
     * @return array<string, mixed>
     */
    public function detail(Order $order): array
    {
        return [
            ...$this->summary($order),
            'correlation_id' => $order->correlation_id,
            'subtotal_display' => Money::format($order->subtotal_cents, $order->currency),
            'shipping_display' => Money::format($order->shipping_cents, $order->currency),
            'destination' => $this->destination($order),
            'should_poll' => $this->shouldPoll($order),
            'notification_state' => $order->notification?->state->value,
            'notification_label' => $order->notification?->state->label(),
            'payment' => $order->payment === null ? null : [
                'state' => $order->payment->state->value,
                'label' => $order->payment->state->label(),
                'provider_reference' => $order->payment->provider_reference,
                'attempt_count' => $order->payment->attempt_count,
                'reconciliation_deadline' => UtcTimestamp::iso($order->payment->reconciliation_deadline),
                'reconciliation_deadline_display' => UtcTimestamp::display($order->payment->reconciliation_deadline),
            ],
            'shipment' => $order->shipment === null ? null : [
                'state' => $order->shipment->state->value,
                'label' => $order->shipment->state->label(),
                'external_reference' => $order->shipment->external_reference,
                'attempt_count' => $order->shipment->attempt_count,
            ],
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'unit_price_display' => Money::format($item->unit_price_cents, $item->currency),
                'line_total_display' => Money::format($item->line_total_cents, $item->currency),
            ])->all(),
            'attempts' => $order->integrationAttempts->map(fn (IntegrationAttempt $attempt): array => [
                'operation' => $attempt->operation,
                'outcome' => $attempt->outcome,
                'http_status' => $attempt->http_status,
                'duration_ms' => $attempt->duration_ms,
                'created_at_display' => UtcTimestamp::display($attempt->created_at),
            ])->all(),
            'timeline' => $this->timeline($order),
        ];
    }

    /**
     * Return the readable timeline for an order.
     *
     * @return list<array<string, mixed>>
     */
    public function timeline(Order $order): array
    {
        return array_values($order->timelineEvents->map(fn (OrderEvent $event): array => [
            'type' => $event->type,
            'message' => $event->message,
            'from_state' => $event->from_state,
            'to_state' => $event->to_state,
            'correlation_id' => $event->correlation_id,
            'created_at' => UtcTimestamp::iso($event->created_at),
            'created_at_display' => UtcTimestamp::display($event->created_at),
        ])->all());
    }

    /**
     * English progress text that does not rely on color.
     */
    public function progressLabel(Order $order): string
    {
        if ($order->status === OrderStatus::Draft) {
            return 'Draft';
        }

        $payment = $order->payment?->state;

        if ($payment === PaymentState::Unknown) {
            return 'Payment confirmation pending';
        }

        if ($payment === PaymentState::Failed) {
            return 'Payment declined';
        }

        if ($payment === PaymentState::NeedsReview) {
            return 'Payment needs review';
        }

        if ($payment === null || $payment === PaymentState::Pending || $payment === PaymentState::Processing) {
            return 'Payment pending';
        }

        $shipment = $order->shipment?->state;

        if ($shipment === null || $shipment === ShipmentState::Pending || $shipment === ShipmentState::Processing) {
            return 'Shipment pending';
        }

        if ($shipment === ShipmentState::NeedsReview) {
            return 'Delivery scheduling delayed';
        }

        if ($shipment === ShipmentState::Failed) {
            return 'Shipment failed';
        }

        $notification = $order->notification?->state;

        if ($notification === NotificationState::Failed) {
            return 'Paid, shipment created, notification not delivered';
        }

        if ($notification !== NotificationState::Sent) {
            return 'Notification pending';
        }

        return 'Completed';
    }

    /**
     * Whether the order screen should keep asking for newer status.
     */
    public function shouldPoll(Order $order): bool
    {
        if ($order->status === OrderStatus::Draft) {
            return false;
        }

        $payment = $order->payment?->state;

        if (in_array($payment, [PaymentState::Pending, PaymentState::Processing, PaymentState::Unknown], true)) {
            return true;
        }

        if ($payment !== PaymentState::Succeeded) {
            return false;
        }

        $shipment = $order->shipment?->state;

        if ($shipment === null || in_array($shipment, [ShipmentState::Pending, ShipmentState::Processing], true)) {
            return true;
        }

        if ($shipment !== ShipmentState::Created) {
            return false;
        }

        $notification = $order->notification?->state;

        return $notification === null || in_array($notification, [NotificationState::Pending, NotificationState::Processing], true);
    }

    private function destination(Order $order): ?string
    {
        if ($order->destination_city === null || $order->destination_country_code === null) {
            return null;
        }

        return $order->destination_city.', '.$order->destination_country_code;
    }
}
