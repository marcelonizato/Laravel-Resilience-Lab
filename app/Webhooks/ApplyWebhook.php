<?php

namespace App\Webhooks;

use App\Domain\Orders\OrderEventRecorder;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\SettlePayment;
use App\Models\PaymentOperation;
use App\Models\WebhookEvent;
use App\Support\Resilience\OperationLease;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies one inbox event exactly once and ignores stale versions.
 *
 * A newer success is kept when an older failure arrives later. A payment that
 * already succeeded or failed does not change state.
 */
final class ApplyWebhook
{
    /**
     * Create the applier.
     */
    public function __construct(
        private readonly SettlePayment $settle,
        private readonly OrderEventRecorder $events,
        private readonly OperationLease $leases,
    ) {}

    /**
     * Move a ready event to processing and return the lease owner.
     */
    public function claim(string $eventId): ?string
    {
        return DB::transaction(function () use ($eventId): ?string {
            $event = WebhookEvent::query()->whereKey($eventId)->lockForUpdate()->first();

            if ($event === null || ! $this->canClaim($event)) {
                return null;
            }

            $owner = $this->leases->owner().':'.Str::uuid();
            $event->state = WebhookState::Processing;
            $event->attempts++;
            $event->lease_owner = $owner;
            $event->lease_expires_at = $this->leases->expiresAt();
            $event->save();

            return $owner;
        });
    }

    /**
     * Apply the event when the caller still owns the lease.
     */
    public function process(string $eventId, string $leaseOwner): void
    {
        DB::transaction(function () use ($eventId, $leaseOwner): void {
            $event = WebhookEvent::query()->whereKey($eventId)->lockForUpdate()->first();

            if ($event === null || $event->state !== WebhookState::Processing || $event->lease_owner !== $leaseOwner) {
                return;
            }

            if ($event->lease_expires_at !== null && $event->lease_expires_at->isPast()) {
                return;
            }

            $this->apply($event);
        });
    }

    /**
     * An event can be claimed when it is waiting, or when a previous lease has expired.
     */
    private function canClaim(WebhookEvent $event): bool
    {
        if ($event->state === WebhookState::Processed || $event->state === WebhookState::Quarantined) {
            return false;
        }

        if ($event->state === WebhookState::Pending) {
            return $event->available_at === null || $event->available_at->lessThanOrEqualTo(now());
        }

        return $event->lease_expires_at === null || $event->lease_expires_at->isPast();
    }

    /**
     * Apply a locked payment event, or quarantine a payload that is no longer usable.
     */
    private function apply(WebhookEvent $event): void
    {
        $data = $this->paymentData($event);

        if ($data === null) {
            $this->quarantine($event, null, 'A webhook was quarantined because its payload is not usable.');

            return;
        }

        $payment = PaymentOperation::query()
            ->where('idempotency_key', $data['idempotency_key'])
            ->lockForUpdate()
            ->first();

        if ($payment === null) {
            $this->retryLater($event);

            return;
        }

        if ($data['amount_cents'] !== $payment->amount_cents || $data['currency'] !== $payment->currency) {
            $this->quarantine($event, $payment, 'A payment webhook was quarantined because the amount did not match.');

            return;
        }

        if ($event->event_version <= $payment->event_version) {
            $this->finish($event);

            return;
        }

        $succeeded = $event->event_type === 'payment.succeeded';

        if ($payment->state === PaymentState::Processing && ! $succeeded) {
            $this->finish($event);

            return;
        }

        if ($payment->state === PaymentState::Succeeded || $payment->state === PaymentState::Failed) {
            $payment->event_version = $event->event_version;
            $payment->save();
            $this->finish($event);

            return;
        }

        $payment->event_version = $event->event_version;

        if ($succeeded) {
            $this->settle->markSucceeded($payment, $data['provider_reference'], 'Payment succeeded after a provider webhook.');
        } else {
            $this->settle->markFailed($payment, 'The payment was declined after a provider webhook.');
        }

        $this->finish($event);
    }

    /**
     * @return array{idempotency_key: string, provider_reference: string, amount_cents: int, currency: string}|null
     */
    private function paymentData(WebhookEvent $event): ?array
    {
        $data = $event->payload['data'] ?? null;

        if (! is_array($data)) {
            return null;
        }

        $key = $data['idempotency_key'] ?? null;
        $reference = $data['provider_reference'] ?? null;
        $amount = $data['amount_cents'] ?? null;
        $currency = $data['currency'] ?? null;

        if (! is_string($key) || ! is_string($reference) || ! is_int($amount) || $currency !== 'USD') {
            return null;
        }

        return [
            'idempotency_key' => $key,
            'provider_reference' => $reference,
            'amount_cents' => $amount,
            'currency' => $currency,
        ];
    }

    /**
     * Leave the event pending when the payment row is not visible yet.
     */
    private function retryLater(WebhookEvent $event): void
    {
        if ($event->attempts >= 10) {
            $this->quarantine($event, null, 'A payment webhook was quarantined because the payment could not be found.');

            return;
        }

        $event->state = WebhookState::Pending;
        $event->available_at = now()->addSeconds(15);
        $event->lease_owner = null;
        $event->lease_expires_at = null;
        $event->save();
    }

    /**
     * Stop processing an event that cannot be applied safely.
     */
    private function quarantine(WebhookEvent $event, ?PaymentOperation $payment, string $message): void
    {
        $event->state = WebhookState::Quarantined;
        $event->lease_owner = null;
        $event->lease_expires_at = null;
        $event->save();

        $order = $payment?->order;

        if ($order !== null) {
            $this->events->record($order, 'webhook.quarantined', $message, null, null);
        }

        report($message.' ['.$event->id.']');
    }

    /**
     * Mark the locked event processed so a duplicate delivery has no further effect.
     */
    private function finish(WebhookEvent $event): void
    {
        $event->state = WebhookState::Processed;
        $event->processed_at = now();
        $event->lease_owner = null;
        $event->lease_expires_at = null;
        $event->save();
    }
}
