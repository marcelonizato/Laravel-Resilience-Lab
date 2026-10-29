<?php

namespace App\Domain\Payments;

use App\Integrations\Contracts\PaymentGateway;
use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Models\PaymentOperation;
use App\Observability\IntegrationAttemptRecorder;
use App\Outbox\PublishOutboxMessages;
use App\Support\Resilience\ProtectedProviderCall;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Looks up unknown payments and settles them without creating another charge.
 *
 * A timeout during lookup leaves the payment unknown. needs_review is used only
 * when the provider reports that no charge exists and the deadline has passed.
 */
final class ReconcilePayments
{
    /**
     * Create the reconciliation command.
     */
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly SettlePayment $settle,
        private readonly IntegrationAttemptRecorder $attempts,
        private readonly PublishOutboxMessages $publisher,
        private readonly ProtectedProviderCall $calls,
    ) {}

    /**
     * Reconcile a batch of unknown payments. Returns how many changed state.
     */
    public function reconcile(int $limit = 50): int
    {
        $ids = PaymentOperation::query()
            ->where('state', PaymentState::Unknown)
            ->orderBy('reconciliation_deadline')
            ->limit($limit)
            ->pluck('id');

        $changed = 0;

        foreach ($ids as $id) {
            if (! is_string($id)) {
                continue;
            }

            if ($this->reconcileOne($id)) {
                $changed++;
            }
        }

        $this->publishQuietly();

        return $changed;
    }

    /**
     * Look up one payment outside a transaction, then record the outcome.
     */
    private function reconcileOne(string $paymentId): bool
    {
        $payment = PaymentOperation::query()->with('order')->find($paymentId);

        if ($payment === null || $payment->order === null || $payment->state !== PaymentState::Unknown) {
            return false;
        }

        $call = $this->calls->execute(
            'payments',
            'lookup',
            1,
            fn (): ProviderResult => $this->gateway->lookup($payment->idempotency_key),
        );

        if (! $call->attempted || $call->result === null) {
            return false;
        }

        $result = $call->result;
        $changed = false;

        DB::transaction(function () use ($payment, $result, &$changed): void {
            $locked = PaymentOperation::query()->whereKey($payment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== PaymentState::Unknown || $locked->order === null) {
                return;
            }

            $this->attempts->record($result, 'payments.lookup', $locked->order->id, $locked->id, $locked->order->correlation_id);

            $status = $result->body['status'] ?? null;

            if ($result->outcome === ProviderOutcome::Succeeded && $status === 'succeeded' && $result->providerReference !== null) {
                $this->settle->markSucceeded($locked, $result->providerReference, 'Payment succeeded after reconciliation.');
                $changed = true;

                return;
            }

            if ($result->outcome === ProviderOutcome::Succeeded && $status === 'failed') {
                $this->settle->markFailed($locked, 'The payment was declined after reconciliation.');
                $changed = true;

                return;
            }

            if ($result->httpStatus === 404 && $this->deadlinePassed($locked)) {
                $this->settle->markNeedsReview(
                    $locked,
                    'Payment needs review because the provider has no charge and the reconciliation deadline has passed.',
                );
                $changed = true;
            }
        });

        return $changed;
    }

    /**
     * A missing charge becomes review only after the recorded deadline.
     */
    private function deadlinePassed(PaymentOperation $payment): bool
    {
        return $payment->reconciliation_deadline !== null && $payment->reconciliation_deadline->isPast();
    }

    /**
     * Publish shipment events created by reconciliation. A queue outage leaves them pending.
     */
    private function publishQuietly(): void
    {
        try {
            $this->publisher->publish();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
