<?php

namespace App\Domain\Payments;

use App\Domain\Notifications\NotificationState;
use App\Domain\Notifications\NotificationTransition;
use App\Domain\Orders\OrderEventRecorder;
use App\Domain\Shipping\ShipmentState;
use App\Domain\Shipping\ShipmentTransition;
use App\Jobs\CreateShipmentJob;
use App\Jobs\DeliverNotificationJob;
use App\Models\OrderNotification;
use App\Models\PaymentOperation;
use App\Models\Shipment;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Recovers operations whose worker stopped while they were processing.
 *
 * An interrupted payment becomes unknown and is reconciled. It is not charged
 * again. Shipments and notifications return to pending because their provider
 * calls are idempotent.
 */
final class RecoverOperationLeases
{
    /**
     * Create the recovery command.
     */
    public function __construct(
        private readonly PaymentTransition $payments,
        private readonly ShipmentTransition $shipments,
        private readonly NotificationTransition $notifications,
        private readonly OrderEventRecorder $events,
        private readonly Dispatcher $bus,
    ) {}

    /**
     * Recover one batch. Returns how many operations changed state.
     */
    public function recover(int $limit = 50): int
    {
        return $this->recoverPayments($limit)
            + $this->recoverShipments($limit)
            + $this->recoverNotifications($limit);
    }

    /**
     * Move an expired payment lease to unknown without calling the provider.
     */
    private function recoverPayments(int $limit): int
    {
        $ids = $this->expiredIds(PaymentOperation::class, PaymentState::Processing, $limit);
        $recovered = 0;

        foreach ($ids as $id) {
            $changed = DB::transaction(function () use ($id): bool {
                $locked = PaymentOperation::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null || ! $this->leaseExpired($locked->state === PaymentState::Processing, $locked->lease_expires_at) || $locked->order === null) {
                    return false;
                }

                $this->payments->assert($locked->state, PaymentState::Unknown);
                $locked->state = PaymentState::Unknown;
                $locked->reconciliation_deadline ??= now()->addMinutes($this->reconciliationMinutes());
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record(
                    $locked->order,
                    'payment.unknown',
                    'Payment processing was interrupted. Confirmation is pending.',
                    PaymentState::Processing->value,
                    PaymentState::Unknown->value,
                );

                return true;
            });

            if ($changed) {
                $recovered++;
            }
        }

        return $recovered;
    }

    /**
     * Return an interrupted shipment to pending and schedule the same operation again.
     */
    private function recoverShipments(int $limit): int
    {
        $ids = $this->expiredIds(Shipment::class, ShipmentState::Processing, $limit);
        $recovered = 0;

        foreach ($ids as $id) {
            $changed = DB::transaction(function () use ($id): bool {
                $locked = Shipment::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null || ! $this->leaseExpired($locked->state === ShipmentState::Processing, $locked->lease_expires_at) || $locked->order === null) {
                    return false;
                }

                $this->shipments->assert($locked->state, ShipmentState::Pending);
                $locked->state = ShipmentState::Pending;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record(
                    $locked->order,
                    'shipment.delayed',
                    'Shipment processing was interrupted. Another attempt was scheduled.',
                    ShipmentState::Processing->value,
                    ShipmentState::Pending->value,
                );

                return true;
            });

            if (! $changed) {
                continue;
            }

            $this->bus->dispatch(new CreateShipmentJob($id));
            $recovered++;
        }

        return $recovered;
    }

    /**
     * Return an interrupted notification to pending and schedule the same operation again.
     */
    private function recoverNotifications(int $limit): int
    {
        $ids = $this->expiredIds(OrderNotification::class, NotificationState::Processing, $limit);
        $recovered = 0;

        foreach ($ids as $id) {
            $changed = DB::transaction(function () use ($id): bool {
                $locked = OrderNotification::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null || ! $this->leaseExpired($locked->state === NotificationState::Processing, $locked->lease_expires_at) || $locked->order === null) {
                    return false;
                }

                $this->notifications->assert($locked->state, NotificationState::Pending);
                $locked->state = NotificationState::Pending;
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record(
                    $locked->order,
                    'notification.retry_scheduled',
                    'Notification processing was interrupted. Another attempt was scheduled.',
                    NotificationState::Processing->value,
                    NotificationState::Pending->value,
                );

                return true;
            });

            if (! $changed) {
                continue;
            }

            $this->bus->dispatch(new DeliverNotificationJob($id));
            $recovered++;
        }

        return $recovered;
    }

    /**
     * @param  class-string<PaymentOperation|Shipment|OrderNotification>  $model
     * @return list<string>
     */
    private function expiredIds(string $model, PaymentState|ShipmentState|NotificationState $state, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $model::query()
            ->where('state', $state->value)
            ->where(function ($query): void {
                $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now());
            })
            ->orderBy('lease_expires_at')
            ->limit($limit)
            ->pluck('id')
            ->all();

        return array_values(array_filter($ids, is_string(...)));
    }

    private function leaseExpired(bool $processing, mixed $expiresAt): bool
    {
        if (! $processing) {
            return false;
        }

        if ($expiresAt === null) {
            return true;
        }

        return $expiresAt instanceof CarbonInterface && $expiresAt->isPast();
    }

    private function reconciliationMinutes(): int
    {
        $minutes = config('resilience.payments.reconciliation_minutes');

        return is_numeric($minutes) ? (int) $minutes : 15;
    }
}
