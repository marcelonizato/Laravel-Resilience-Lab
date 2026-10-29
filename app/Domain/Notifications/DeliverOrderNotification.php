<?php

namespace App\Domain\Notifications;

use App\Domain\Orders\OrderEventRecorder;
use App\Integrations\Contracts\NotificationGateway;
use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Jobs\DeliverNotificationJob;
use App\Models\Order;
use App\Models\OrderNotification;
use App\Observability\IntegrationAttemptRecorder;
use App\Observability\OperationContext;
use App\Outbox\OutboxConsumption;
use App\Support\Resilience\DeferralMessage;
use App\Support\Resilience\FollowUpDispatch;
use App\Support\Resilience\OperationLease;
use App\Support\Resilience\ProtectedCallResult;
use App\Support\Resilience\ProtectedProviderCall;
use Illuminate\Support\Facades\DB;

/**
 * Delivers a notification without changing payment or shipment state.
 *
 * Coordination refusals are rescheduled without consuming the provider attempt budget.
 */
final class DeliverOrderNotification
{
    /**
     * Create the notification command.
     */
    public function __construct(
        private readonly NotificationGateway $gateway,
        private readonly NotificationTransition $transitions,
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
     * Deliver the notification when it is still pending.
     */
    public function handle(string $notificationId, ?string $outboxMessageId = null): void
    {
        $notification = OrderNotification::query()->with('order')->find($notificationId);

        if ($notification === null || $notification->order === null) {
            return;
        }

        $this->context->replace([
            'correlation_id' => $notification->order->correlation_id,
            'order_id' => $notification->order->id,
            'operation_id' => $notification->id,
            'event_id' => null,
            'provider' => 'notifications',
            'attempt' => $notification->attempt_count + 1,
        ]);

        if (! $this->claim($notification, $outboxMessageId)) {
            return;
        }

        $order = $notification->order;
        $call = $this->calls->execute(
            'notifications',
            'deliver',
            $notification->attempt_count + 1,
            fn (): ProviderResult => $this->gateway->deliver(
                $notification->idempotency_key,
                $order->id,
                'Your order has been paid and a shipment was created.',
            ),
        );

        if (! $call->attempted || $call->result === null) {
            $this->defer($notification, $order, $call);

            return;
        }

        $result = $call->result;
        $followUpSeconds = null;

        DB::transaction(function () use ($notification, $order, $result, $call, &$followUpSeconds): void {
            $locked = OrderNotification::query()->whereKey($notification->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== NotificationState::Processing) {
                return;
            }

            $this->attempts->record($result, 'notifications.deliver', $order->id, $locked->id, $order->correlation_id);
            $locked->attempt_count++;
            $retryable = $result->outcome === ProviderOutcome::Transient || $result->outcome === ProviderOutcome::Unknown;

            if ($result->outcome === ProviderOutcome::Succeeded) {
                $this->transitions->assert($locked->state, NotificationState::Sent);
                $locked->state = NotificationState::Sent;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record($order, 'notification.sent', 'Notification recorded.', NotificationState::Processing->value, NotificationState::Sent->value);

                return;
            }

            if (! $retryable || $locked->attempt_count >= $this->budget()) {
                $this->transitions->assert($locked->state, NotificationState::Failed);
                $locked->state = NotificationState::Failed;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $message = $result->httpStatus === 429
                    ? 'Notification could not be delivered after the provider kept asking us to wait. Payment and shipment were not changed.'
                    : 'Notification could not be delivered. Payment and shipment were not changed.';
                $this->events->record(
                    $order,
                    'notification.failed',
                    $message,
                    NotificationState::Processing->value,
                    NotificationState::Failed->value,
                );

                return;
            }

            $this->returnToPending($locked, $order, $result->httpStatus === 429
                ? 'The provider asked us to wait before another notification attempt.'
                : 'Notification delivery was delayed. Another attempt was scheduled.', $call->delaySeconds);
            $followUpSeconds = $call->delaySeconds;
        });

        if ($followUpSeconds === null) {
            return;
        }

        $this->followUps->dispatch(new DeliverNotificationJob($notification->id), $followUpSeconds, true);
    }

    /**
     * Put the notification back in the queue without counting a provider attempt.
     */
    private function defer(OrderNotification $notification, Order $order, ProtectedCallResult $call): void
    {
        $scheduled = false;

        DB::transaction(function () use ($notification, $order, $call, &$scheduled): void {
            $locked = OrderNotification::query()->whereKey($notification->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== NotificationState::Processing) {
                return;
            }

            $this->returnToPending($locked, $order, $this->deferrals->for($call->reason), $call->delaySeconds);
            $scheduled = true;
        });

        if ($scheduled) {
            $this->followUps->dispatch(new DeliverNotificationJob($notification->id), $call->delaySeconds, false);
        }
    }

    /**
     * Return a processing notification to pending and record the scheduled delay.
     */
    private function returnToPending(OrderNotification $locked, Order $order, string $message, int $delaySeconds): void
    {
        $this->transitions->assert($locked->state, NotificationState::Pending);
        $locked->state = NotificationState::Pending;
        $locked->lease_owner = null;
        $locked->lease_expires_at = null;
        $locked->save();
        $this->events->record(
            $order,
            'notification.retry_scheduled',
            $message,
            NotificationState::Processing->value,
            NotificationState::Pending->value,
            ['delay_seconds' => $delaySeconds],
        );
    }

    /**
     * Move a pending notification to processing before any HTTP call.
     *
     * Consumption of the outbox event is stored in this same transaction.
     */
    private function claim(OrderNotification $notification, ?string $outboxMessageId): bool
    {
        return DB::transaction(function () use ($notification, $outboxMessageId): bool {
            $locked = OrderNotification::query()->whereKey($notification->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== NotificationState::Pending) {
                return false;
            }

            if ($outboxMessageId !== null && ! $this->consumption->claim($outboxMessageId)) {
                return false;
            }

            $this->transitions->assert($locked->state, NotificationState::Processing);
            $locked->state = NotificationState::Processing;
            $locked->lease_owner = $this->leases->owner();
            $locked->lease_expires_at = $this->leases->expiresAt();
            $locked->save();

            return true;
        });
    }

    private function budget(): int
    {
        $budget = config('resilience.notifications.attempt_budget');

        return is_numeric($budget) ? (int) $budget : 3;
    }
}
