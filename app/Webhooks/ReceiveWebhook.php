<?php

namespace App\Webhooks;

use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Observability\OperationContext;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Validates a webhook and stores it before acknowledging the delivery.
 *
 * Dispatch is only an optimization. A queue outage leaves the row pending so
 * the inbox scanner can recover it. Persistence failure does not return success.
 */
final class ReceiveWebhook
{
    /**
     * @var list<string>
     */
    private const PROVIDERS = ['payments', 'shipping', 'notifications'];

    /**
     * Create the receiver.
     */
    public function __construct(
        private readonly WebhookSignature $signatures,
        private readonly Dispatcher $bus,
        private readonly OperationContext $context,
    ) {}

    /**
     * Accept one raw delivery. The body bytes are the bytes that were signed.
     */
    public function accept(string $provider, string $body, ?string $timestamp, ?string $signature): WebhookAcceptance
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return new WebhookAcceptance(404, [
                'message' => 'The webhook provider is not supported.',
            ]);
        }

        $maxBytes = config('resilience.webhooks.max_bytes');
        $maxBytes = is_numeric($maxBytes) ? (int) $maxBytes : 65536;

        if (strlen($body) > $maxBytes) {
            return new WebhookAcceptance(413, [
                'message' => 'The webhook payload is too large.',
            ]);
        }

        $secret = $this->secret($provider);

        if ($secret === null || ! $this->signatures->accepts($secret, $body, $timestamp, $signature)) {
            return new WebhookAcceptance(401, [
                'message' => 'The webhook signature is invalid.',
            ]);
        }

        $payload = $this->payload($provider, $body);

        if ($payload === null || $timestamp === null) {
            return new WebhookAcceptance(422, [
                'message' => 'The webhook payload does not match the expected event schema.',
            ]);
        }

        $this->context->replace([
            'event_id' => $payload['external_id'],
            'provider' => $provider,
        ]);

        try {
            $event = DB::transaction(function () use ($provider, $payload, $timestamp): WebhookEvent {
                return WebhookEvent::query()->create([
                    'provider' => $provider,
                    'external_id' => $payload['external_id'],
                    'event_type' => $payload['event_type'],
                    'event_version' => $payload['event_version'],
                    'payload' => $payload['body'],
                    'signature_timestamp' => $timestamp,
                    'received_at' => now(),
                    'state' => WebhookState::Pending,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return new WebhookAcceptance(200, [
                'message' => 'The webhook was already accepted.',
                'duplicate' => true,
            ]);
        }

        $this->dispatchQuietly($event->id);

        return new WebhookAcceptance(202, [
            'message' => 'The webhook was accepted.',
            'duplicate' => false,
        ]);
    }

    /**
     * Best-effort dispatch. The inbox row remains pending when the queue is down.
     */
    private function dispatchQuietly(string $eventId): void
    {
        try {
            $this->bus->dispatch(new ProcessWebhookEvent($eventId));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function secret(string $provider): ?string
    {
        $secrets = config('resilience.webhooks.secrets');

        if (! is_array($secrets)) {
            return null;
        }

        $secret = $secrets[$provider] ?? null;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * @return array{external_id: string, event_type: string, event_version: int, body: array<string, mixed>}|null
     */
    private function payload(string $provider, string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        if ($provider !== 'payments') {
            return null;
        }

        $id = $decoded['id'] ?? null;
        $type = $decoded['type'] ?? null;
        $version = $decoded['version'] ?? null;
        $data = $decoded['data'] ?? null;

        if (! is_string($id) || $id === '' || strlen($id) > 128) {
            return null;
        }

        if (! in_array($type, ['payment.succeeded', 'payment.failed'], true)) {
            return null;
        }

        if (! is_int($version) || $version < 1) {
            return null;
        }

        if (! is_array($data)) {
            return null;
        }

        $key = $data['idempotency_key'] ?? null;
        $reference = $data['provider_reference'] ?? null;
        $amount = $data['amount_cents'] ?? null;
        $currency = $data['currency'] ?? null;

        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            return null;
        }

        if (! is_string($reference) || $reference === '' || strlen($reference) > 255) {
            return null;
        }

        if (! is_int($amount) || $amount < 0 || $currency !== 'USD') {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return [
            'external_id' => $id,
            'event_type' => $type,
            'event_version' => $version,
            'body' => $decoded,
        ];
    }
}
