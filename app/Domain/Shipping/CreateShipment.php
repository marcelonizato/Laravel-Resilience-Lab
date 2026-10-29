<?php

namespace App\Domain\Shipping;

use App\Domain\Notifications\NotificationState;
use App\Domain\Orders\OrderEventRecorder;
use App\Integrations\Contracts\ShippingGateway;
use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Jobs\CreateShipmentJob;
use App\Models\Order;
use App\Models\OrderNotification;
use App\Models\OutboxMessage;
use App\Models\Shipment;
use App\Observability\IntegrationAttemptRecorder;
use App\Observability\OperationContext;
use App\Outbox\OutboxConsumption;
use App\Outbox\OutboxState;
use App\Outbox\OutboxType;
use App\Support\Resilience\DeferralMessage;
use App\Support\Resilience\FollowUpDispatch;
use App\Support\Resilience\OperationLease;
use App\Support\Resilience\ProtectedCallResult;
use App\Support\Resilience\ProtectedProviderCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a shipment outside a database transaction.
 *
 * A timeout is rescheduled. It does not undo a successful payment. Coordination
 * refusals are rescheduled without consuming the provider attempt budget.
 */
final class CreateShipment
{
    /**
     * Create the shipment command.
     */
    public function __construct(
        private readonly ShippingGateway $shipping,
        private readonly ShipmentTransition $transitions,
        private readonly OrderEventRecorder $events,
        private readonly IntegrationAttemptRecorder $attempts,
        private readonly ProtectedProviderCall $calls,
        private readonly FollowUpDispatch $followUps,
        private readonly DeferralMessage $deferrals,
        private readonly OutboxConsumption $consumption,
        private readonly OperationLease $leases,
        private readonly OperationContext $context,
    ) {}

    /**
     * Process the shipment when it is still pending.
     */
    public function handle(string $shipmentId, ?string $outboxMessageId = null): void
    {
        $shipment = Shipment::query()->with('order')->find($shipmentId);

        if ($shipment === null || $shipment->order === null) {
            return;
        }

        $this->context->replace([
            'correlation_id' => $shipment->order->correlation_id,
            'order_id' => $shipment->order->id,
            'operation_id' => $shipment->id,
            'event_id' => null,
            'provider' => 'shipping',
            'attempt' => $shipment->attempt_count + 1,
        ]);

        if (! $this->claim($shipment, $outboxMessageId)) {
            return;
        }

        $order = $shipment->order;
        $call = $this->calls->execute(
            'shipping',
            'create',
            $shipment->attempt_count + 1,
            fn (): ProviderResult => $this->shipping->createShipment(
                $shipment->idempotency_key,
                $order->id,
                $shipment->destination_city,
                $shipment->destination_country_code,
            ),
        );

        if (! $call->attempted || $call->result === null) {
            $this->defer($shipment, $order, $call);

            return;
        }

        $result = $call->result;
        $followUpSeconds = null;

        DB::transaction(function () use ($shipment, $order, $result, $call, &$followUpSeconds): void {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== ShipmentState::Processing) {
                return;
            }

            $this->attempts->record($result, 'shipping.create', $order->id, $locked->id, $order->correlation_id);
            $locked->attempt_count++;

            if ($result->outcome === ProviderOutcome::Succeeded && $result->providerReference !== null) {
                $this->transitions->assert($locked->state, ShipmentState::Created);
                $locked->state = ShipmentState::Created;
                $locked->external_reference = $result->providerReference;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record($order, 'shipment.created', 'Shipment created.', ShipmentState::Processing->value, ShipmentState::Created->value, [
                    'external_reference' => $result->providerReference,
                ]);
                $this->requestNotification($order);

                return;
            }

            if ($result->outcome === ProviderOutcome::Failed) {
                $this->transitions->assert($locked->state, ShipmentState::Failed);
                $locked->state = ShipmentState::Failed;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record($order, 'shipment.failed', 'The shipment was rejected.', ShipmentState::Processing->value, ShipmentState::Failed->value);

                return;
            }

            if ($locked->attempt_count >= $this->budget()) {
                $this->transitions->assert($locked->state, ShipmentState::NeedsReview);
                $locked->state = ShipmentState::NeedsReview;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $message = $result->httpStatus === 429
                    ? 'Delivery scheduling delayed. The provider kept asking us to wait.'
                    : 'Delivery scheduling delayed. The shipment needs review.';
                $this->events->record(
                    $order,
                    'shipment.needs_review',
                    $message,
                    ShipmentState::Processing->value,
                    ShipmentState::NeedsReview->value,
                );

                return;
            }

            $this->returnToPending($locked, $order, $result->httpStatus === 429
                ? 'The provider asked us to wait before another shipment attempt.'
                : 'Delivery scheduling delayed.', $call->delaySeconds);
            $followUpSeconds = $call->delaySeconds;
        });

        if ($followUpSeconds === null) {
            return;
        }

        $this->followUps->dispatch(new CreateShipmentJob($shipment->id), $followUpSeconds, true);
    }

    /**
     * Put the shipment back in the queue without counting a provider attempt.
     */
    private function defer(Shipment $shipment, Order $order, ProtectedCallResult $call): void
    {
        $scheduled = false;

        DB::transaction(function () use ($shipment, $order, $call, &$scheduled): void {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== ShipmentState::Processing) {
                return;
            }

            $this->returnToPending($locked, $order, $this->deferrals->for($call->reason), $call->delaySeconds);
            $scheduled = true;
        });

        if ($scheduled) {
            $this->followUps->dispatch(new CreateShipmentJob($shipment->id), $call->delaySeconds, false);
        }
    }

    /**
     * Return a processing shipment to pending and record the scheduled delay.
     */
    private function returnToPending(Shipment $locked, Order $order, string $message, int $delaySeconds): void
    {
        $this->transitions->assert($locked->state, ShipmentState::Pending);
        $locked->state = ShipmentState::Pending;
        $locked->lease_owner = null;
        $locked->lease_expires_at = null;
        $locked->save();
        $this->events->record(
            $order,
            'shipment.delayed',
            $message,
            ShipmentState::Processing->value,
            ShipmentState::Pending->value,
            ['delay_seconds' => $delaySeconds],
        );
    }

    /**
     * Move a pending shipment to processing before any HTTP call.
     *
     * Consumption of the outbox event is stored in this same transaction.
     */
    private function claim(Shipment $shipment, ?string $outboxMessageId): bool
    {
        return DB::transaction(function () use ($shipment, $outboxMessageId): bool {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== ShipmentState::Pending) {
                return false;
            }

            if ($outboxMessageId !== null && ! $this->consumption->claim($outboxMessageId)) {
                return false;
            }

            $this->transitions->assert($locked->state, ShipmentState::Processing);
            $locked->state = ShipmentState::Processing;
            $locked->lease_owner = $this->leases->owner();
            $locked->lease_expires_at = $this->leases->expiresAt();
            $locked->save();

            return true;
        });
    }

    /**
     * Store the notification request in the same transaction as the created shipment.
     */
    private function requestNotification(Order $order): void
    {
        if ($order->notification()->exists()) {
            return;
        }

        $notification = OrderNotification::query()->create([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'state' => NotificationState::Pending,
        ]);

        OutboxMessage::query()->create([
            'type' => OutboxType::NotificationRequested,
            'version' => 1,
            'payload' => [
                'order_id' => $order->id,
                'notification_id' => $notification->id,
                'correlation_id' => $order->correlation_id,
            ],
            'state' => OutboxState::Pending,
        ]);

        $this->events->record($order, 'notification.requested', 'Notification requested.', null, NotificationState::Pending->value);
    }

    private function budget(): int
    {
        $budget = config('resilience.shipping.attempt_budget');

        return is_numeric($budget) ? (int) $budget : 3;
    }
}
