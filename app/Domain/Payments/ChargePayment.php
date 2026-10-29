<?php

namespace App\Domain\Payments;

use App\Domain\Orders\OrderEventRecorder;
use App\Integrations\Contracts\PaymentGateway;
use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Jobs\ProcessPayment;
use App\Models\Order;
use App\Models\PaymentOperation;
use App\Observability\IntegrationAttemptRecorder;
use App\Observability\OperationContext;
use App\Outbox\OutboxConsumption;
use App\Support\Resilience\DeferralMessage;
use App\Support\Resilience\FollowUpDispatch;
use App\Support\Resilience\OperationLease;
use App\Support\Resilience\ProtectedCallResult;
use App\Support\Resilience\ProtectedProviderCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Charges a payment outside a database transaction, then records the outcome.
 *
 * A timeout is stored as unknown and is not retried. A transient HTTP error is
 * rescheduled with the same payment identity until the attempt budget is spent.
 * An open circuit, local rate limit, or busy semaphore reschedules the same
 * identity without calling the provider and without consuming that budget.
 * The outbox event is consumed in the same transaction that claims the payment.
 */
final class ChargePayment
{
    /**
     * Create the charge command.
     */
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly PaymentTransition $transitions,
        private readonly OrderEventRecorder $events,
        private readonly IntegrationAttemptRecorder $attempts,
        private readonly ProtectedProviderCall $calls,
        private readonly FollowUpDispatch $followUps,
        private readonly DeferralMessage $deferrals,
        private readonly OutboxConsumption $consumption,
        private readonly SettlePayment $settle,
        private readonly OperationLease $leases,
        private readonly OperationContext $context,
    ) {}

    /**
     * Process the current payment when it is still pending.
     */
    public function handle(string $paymentOperationId, ?string $outboxMessageId = null): void
    {
        $payment = PaymentOperation::query()->with('order')->find($paymentOperationId);

        if ($payment === null || $payment->order === null) {
            return;
        }

        $this->context->replace([
            'correlation_id' => $payment->order->correlation_id,
            'order_id' => $payment->order->id,
            'operation_id' => $payment->id,
            'event_id' => null,
            'provider' => 'payments',
            'attempt' => $payment->attempt_count + 1,
        ]);

        if (! $this->claim($payment, $outboxMessageId)) {
            return;
        }

        $order = $payment->order;
        $call = $this->calls->execute(
            'payments',
            'charge',
            $payment->attempt_count + 1,
            fn (): ProviderResult => $this->gateway->charge(
                $payment->idempotency_key,
                $payment->amount_cents,
                $payment->currency,
                $order->id,
            ),
        );

        if (! $call->attempted || $call->result === null) {
            $this->defer($payment, $order, $call);

            return;
        }

        $result = $call->result;

        Log::info('provider.call.completed', [
            'operation' => 'payments.charge',
            'order_id' => $order->id,
            'operation_id' => $payment->id,
            'correlation_id' => $order->correlation_id,
            'outcome' => $result->outcome->value,
        ]);

        $followUpSeconds = null;

        DB::transaction(function () use ($payment, $order, $result, $call, &$followUpSeconds): void {
            $locked = PaymentOperation::query()->whereKey($payment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== PaymentState::Processing) {
                return;
            }

            $this->attempts->record($result, 'payments.charge', $order->id, $locked->id, $order->correlation_id);
            $locked->attempt_count++;

            if ($result->outcome === ProviderOutcome::Succeeded && $result->providerReference !== null) {
                $this->settle->markSucceeded($locked, $result->providerReference, 'Payment succeeded.');

                return;
            }

            if ($result->outcome === ProviderOutcome::Failed) {
                $this->settle->markFailed($locked, 'The payment was declined.');

                return;
            }

            if ($result->outcome === ProviderOutcome::Unknown) {
                $this->transitions->assert($locked->state, PaymentState::Unknown);
                $locked->state = PaymentState::Unknown;
                $minutes = config('resilience.payments.reconciliation_minutes');
                $locked->reconciliation_deadline = now()->addMinutes(is_numeric($minutes) ? (int) $minutes : 15);
                $locked->lease_owner = null;
                $locked->lease_expires_at = null;
                $locked->save();
                $this->events->record(
                    $order,
                    'payment.unknown',
                    'Payment confirmation pending.',
                    PaymentState::Processing->value,
                    PaymentState::Unknown->value,
                );

                return;
            }

            if ($locked->attempt_count >= $this->budget()) {
                $message = $result->httpStatus === 429
                    ? 'Payment needs review after the provider kept asking us to wait.'
                    : 'Payment needs review after the provider stayed unavailable.';
                $this->settle->markNeedsReview($locked, $message);

                return;
            }

            $this->returnToPending($locked, $order, $result->httpStatus === 429
                ? 'The provider asked us to wait before another payment attempt.'
                : 'The payment provider was unavailable. Another attempt was scheduled.', $call->delaySeconds);
            $followUpSeconds = $call->delaySeconds;
        });

        if ($followUpSeconds === null) {
            return;
        }

        $this->followUps->dispatch(new ProcessPayment($payment->id), $followUpSeconds, true);
    }

    /**
     * Put the payment back in the queue without counting a provider attempt.
     */
    private function defer(PaymentOperation $payment, Order $order, ProtectedCallResult $call): void
    {
        $scheduled = false;

        DB::transaction(function () use ($payment, $order, $call, &$scheduled): void {
            $locked = PaymentOperation::query()->whereKey($payment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== PaymentState::Processing) {
                return;
            }

            $this->returnToPending($locked, $order, $this->deferrals->for($call->reason), $call->delaySeconds);
            $scheduled = true;
        });

        if ($scheduled) {
            $this->followUps->dispatch(new ProcessPayment($payment->id), $call->delaySeconds, false);
        }
    }

    /**
     * Return a processing payment to pending and record the scheduled delay.
     */
    private function returnToPending(PaymentOperation $locked, Order $order, string $message, int $delaySeconds): void
    {
        $this->transitions->assert($locked->state, PaymentState::Pending);
        $locked->state = PaymentState::Pending;
        $locked->lease_owner = null;
        $locked->lease_expires_at = null;
        $locked->save();
        $this->events->record(
            $order,
            'payment.retry_scheduled',
            $message,
            PaymentState::Processing->value,
            PaymentState::Pending->value,
            ['delay_seconds' => $delaySeconds],
        );
    }

    /**
     * Move a pending payment to processing before any HTTP call.
     *
     * Consumption of the outbox event is stored in this same transaction.
     */
    private function claim(PaymentOperation $payment, ?string $outboxMessageId): bool
    {
        return DB::transaction(function () use ($payment, $outboxMessageId): bool {
            $locked = PaymentOperation::query()->whereKey($payment->id)->lockForUpdate()->first();

            if ($locked === null || $locked->state !== PaymentState::Pending) {
                return false;
            }

            if ($outboxMessageId !== null && ! $this->consumption->claim($outboxMessageId)) {
                return false;
            }

            $this->transitions->assert($locked->state, PaymentState::Processing);
            $locked->state = PaymentState::Processing;
            $locked->lease_owner = $this->leases->owner();
            $locked->lease_expires_at = $this->leases->expiresAt();
            $locked->save();

            return true;
        });
    }

    private function budget(): int
    {
        $budget = config('resilience.payments.attempt_budget');

        return is_numeric($budget) ? (int) $budget : 3;
    }
}
