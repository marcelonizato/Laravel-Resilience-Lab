<?php

namespace App\Outbox;

use App\Jobs\CreateShipmentJob;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\ProcessPayment;
use App\Models\OutboxMessage;
use App\Observability\OperationContext;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publishes pending outbox messages after their business transaction has committed.
 *
 * A crash after dispatch and before the published mark can deliver the same event
 * again. Consumers keep the same operation identity and ignore duplicate effects.
 */
final class PublishOutboxMessages
{
    /**
     * Create the publisher.
     */
    public function __construct(
        private readonly Dispatcher $bus,
        private readonly OperationContext $context,
    ) {}

    /**
     * Publish ready messages. Returns how many were marked published.
     */
    public function publish(int $limit = 50): int
    {
        $published = 0;

        for ($round = 0; $round < 10; $round++) {
            $count = $this->publishBatch($limit);
            $published += $count;

            if ($count === 0) {
                break;
            }
        }

        return $published;
    }

    /**
     * Claim one batch, dispatch it outside the claim transaction, and mark the result.
     */
    private function publishBatch(int $limit): int
    {
        /** @var list<string> $ids */
        $ids = DB::transaction(function () use ($limit): array {
            $this->releaseExpiredLeases();

            $messages = OutboxMessage::query()
                ->where('state', OutboxState::Pending)
                ->where(function ($query): void {
                    $query->whereNull('available_at')->orWhere('available_at', '<=', now());
                })
                ->orderBy('created_at')
                ->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            $claimed = [];

            foreach ($messages as $message) {
                $message->state = OutboxState::Publishing;
                $message->attempts++;
                $host = gethostname();
                $pid = getmypid();
                $message->lease_owner = (is_string($host) ? $host : 'unknown').':'.(is_int($pid) ? $pid : 0);
                $message->lease_expires_at = now()->addSeconds(30);
                $message->save();
                $claimed[] = $message->id;
            }

            return $claimed;
        });

        $published = 0;

        foreach ($ids as $id) {
            $message = OutboxMessage::query()->find($id);

            if ($message === null || $message->state !== OutboxState::Publishing) {
                continue;
            }

            if ($message->attempts >= 20) {
                $this->quarantine($message, 'The outbox message exceeded its publication attempts.');

                continue;
            }

            $job = $this->jobFor($message);

            if ($job === null) {
                $this->quarantine($message, 'The outbox message type or payload is not supported.');

                continue;
            }

            $payload = $message->payload;
            $this->context->replace([
                'correlation_id' => is_string($payload['correlation_id'] ?? null) ? $payload['correlation_id'] : null,
                'order_id' => is_string($payload['order_id'] ?? null) ? $payload['order_id'] : null,
                'operation_id' => null,
                'event_id' => null,
                'provider' => null,
                'attempt' => $message->attempts,
            ]);

            Log::info('outbox.dispatch', [
                'outbox_id' => $message->id,
                'type' => $message->type,
            ]);

            try {
                $this->bus->dispatch($job);
            } catch (Throwable $exception) {
                report($exception);
                $message->state = OutboxState::Pending;
                $message->available_at = now()->addSeconds(5);
                $message->lease_owner = null;
                $message->lease_expires_at = null;
                $message->save();

                continue;
            }

            $message->state = OutboxState::Published;
            $message->published_at = now();
            $message->lease_owner = null;
            $message->lease_expires_at = null;
            $message->save();
            $published++;
        }

        return $published;
    }

    /**
     * Return leases whose publisher stopped before marking the message published.
     */
    private function releaseExpiredLeases(): void
    {
        OutboxMessage::query()
            ->where('state', OutboxState::Publishing)
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<', now())
            ->update([
                'state' => OutboxState::Pending->value,
                'lease_owner' => null,
                'lease_expires_at' => null,
            ]);
    }

    /**
     * Build the consumer job for a supported event.
     */
    private function jobFor(OutboxMessage $message): ProcessPayment|CreateShipmentJob|DeliverNotificationJob|null
    {
        $payload = $message->payload;

        return match ($message->type) {
            OutboxType::OrderPlaced => is_string($payload['payment_operation_id'] ?? null)
                ? new ProcessPayment($payload['payment_operation_id'], $message->id)
                : null,
            OutboxType::ShipmentRequested => is_string($payload['shipment_id'] ?? null)
                ? new CreateShipmentJob($payload['shipment_id'], $message->id)
                : null,
            OutboxType::NotificationRequested => is_string($payload['notification_id'] ?? null)
                ? new DeliverNotificationJob($payload['notification_id'], $message->id)
                : null,
            default => null,
        };
    }

    /**
     * Stop retrying an event the publisher cannot deliver safely.
     */
    private function quarantine(OutboxMessage $message, string $reason): void
    {
        $message->state = OutboxState::Quarantined;
        $message->lease_owner = null;
        $message->lease_expires_at = null;
        $message->save();

        report($reason.' ['.$message->id.']');
    }
}
