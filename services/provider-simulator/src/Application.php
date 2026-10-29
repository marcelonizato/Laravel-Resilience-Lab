<?php

namespace ProviderSimulator;

/**
 * HTTP front for the simulated payment, shipping, and notification providers.
 *
 * Normal mode stores the effect and answers. Slow mode waits before committing
 * a side effect and ignores client disconnects. Response-lost mode stores the
 * effect first, then waits, so a lookup during the wait already finds the row.
 * Unavailable and fail-first modes answer 503 with no effect. Rate-limited mode
 * answers 429 with Retry-After and stores nothing. Malformed mode answers 200
 * with invalid JSON or a body that omits required fields, and stores nothing.
 */
final class Application
{
    private const PROVIDERS = ['payments', 'shipping', 'notifications'];

    /**
     * Create the HTTP application over a durable ledger.
     */
    public function __construct(
        private readonly Ledger $ledger,
        private readonly string $internalToken,
        private readonly Sleeper $sleeper = new SystemSleeper,
    ) {}

    /**
     * Handle one HTTP request and return a JSON response.
     *
     * @param  array<string, string>  $headers
     */
    public function handle(string $method, string $path, string $body, array $headers = []): HttpResponse
    {
        $method = strtoupper($method);
        $path = rtrim($path, '/') ?: '/';

        if ($method === 'GET' && $path === '/health') {
            return new HttpResponse(200, ['status' => 'ok']);
        }

        if ($method === 'POST' && $path === '/payments') {
            return $this->createPayment($body);
        }

        if ($method === 'GET' && preg_match('#^/payments/by-key/([^/]+)$#', $path, $matches) === 1) {
            return $this->showPayment(rawurldecode($matches[1]));
        }

        if ($method === 'POST' && $path === '/shipping/quotes') {
            return $this->createQuote();
        }

        if ($method === 'POST' && $path === '/shipments') {
            return $this->createShipment($body);
        }

        if ($method === 'POST' && $path === '/notifications') {
            return $this->createNotification($body);
        }

        if ($method === 'PUT' && preg_match('#^/control/providers/(payments|shipping|notifications)$#', $path, $matches) === 1) {
            return $this->authorized($headers, fn (): HttpResponse => $this->configure($matches[1], $body));
        }

        if ($method === 'POST' && $path === '/control/reset') {
            return $this->authorized($headers, function (): HttpResponse {
                $this->ledger->reset();

                return new HttpResponse(200, [
                    'message' => 'The simulator ledger was reset and every provider returned to normal mode.',
                ]);
            });
        }

        if ($method === 'GET' && $path === '/control/ledger') {
            return $this->authorized($headers, fn (): HttpResponse => new HttpResponse(200, $this->ledger->snapshot()));
        }

        if ($method === 'POST' && $path === '/control/webhooks') {
            return $this->authorized($headers, fn (): HttpResponse => $this->enqueueWebhooks($body));
        }

        return new HttpResponse(404, [
            'message' => 'The requested simulator resource was not found.',
        ]);
    }

    /**
     * Charge a payment once for an idempotency key.
     */
    private function createPayment(string $body): HttpResponse
    {
        $payload = $this->decode($body);

        if ($payload === null) {
            return $this->malformed();
        }

        $key = $payload['idempotency_key'] ?? null;
        $amount = $payload['amount_cents'] ?? null;
        $currency = $payload['currency'] ?? null;

        if (! is_string($key) || $key === '' || ! is_int($amount) || $amount < 0 || $currency !== 'USD') {
            return new HttpResponse(422, [
                'message' => 'A payment requires an idempotency key, a non-negative integer amount in cents, and the USD currency.',
            ]);
        }

        $refused = $this->refuse('payments');

        if ($refused !== null) {
            return $refused;
        }

        $mode = $this->ledger->mode('payments');

        if ($mode === 'slow') {
            $this->wait('payments');
        }

        $result = $this->ledger->charge($key, $amount, $currency);

        if ($mode === 'response_lost') {
            $this->wait('payments');
        }

        return new HttpResponse($result['created'] ? 201 : 200, [
            'provider_reference' => $result['row']['provider_reference'],
            'status' => $result['row']['status'],
            'amount_cents' => (int) $result['row']['amount_cents'],
            'currency' => $result['row']['currency'],
            'replayed' => ! $result['created'],
        ]);
    }

    /**
     * Look up a payment by the key the caller sent when it was created.
     */
    private function showPayment(string $key): HttpResponse
    {
        $charge = $this->ledger->findCharge($key);

        if ($charge === null) {
            return new HttpResponse(404, [
                'message' => 'No payment is stored for that idempotency key.',
            ]);
        }

        return new HttpResponse(200, [
            'provider_reference' => $charge['provider_reference'],
            'status' => $charge['status'],
            'amount_cents' => (int) $charge['amount_cents'],
            'currency' => $charge['currency'],
        ]);
    }

    /**
     * Offer a fixed demonstration shipping price.
     */
    private function createQuote(): HttpResponse
    {
        $refused = $this->refuse('shipping');

        if ($refused !== null) {
            return $refused;
        }

        $mode = $this->ledger->mode('shipping');

        if ($mode === 'slow') {
            $this->wait('shipping');
        }

        $quote = $this->ledger->quote(750, 'USD');

        if ($mode === 'response_lost') {
            $this->wait('shipping');
        }

        return new HttpResponse(201, [
            'provider_reference' => $quote['id'],
            'amount_cents' => (int) $quote['amount_cents'],
            'currency' => $quote['currency'],
            'status' => 'quoted',
        ]);
    }

    /**
     * Create a shipment once for an idempotency key.
     */
    private function createShipment(string $body): HttpResponse
    {
        $payload = $this->decode($body);

        if ($payload === null) {
            return $this->malformed();
        }

        $key = $payload['idempotency_key'] ?? null;
        $orderId = $payload['order_id'] ?? null;

        if (! is_string($key) || $key === '' || ! is_string($orderId) || $orderId === '') {
            return new HttpResponse(422, [
                'message' => 'A shipment requires an idempotency key and an order id.',
            ]);
        }

        $refused = $this->refuse('shipping');

        if ($refused !== null) {
            return $refused;
        }

        $mode = $this->ledger->mode('shipping');

        if ($mode === 'slow') {
            $this->wait('shipping');
        }

        $result = $this->ledger->shipment($key, $orderId);

        if ($mode === 'response_lost') {
            $this->wait('shipping');
        }

        return new HttpResponse($result['created'] ? 201 : 200, [
            'provider_reference' => $result['row']['provider_reference'],
            'status' => $result['row']['status'],
            'replayed' => ! $result['created'],
        ]);
    }

    /**
     * Record a notification once for an idempotency key.
     */
    private function createNotification(string $body): HttpResponse
    {
        $payload = $this->decode($body);

        if ($payload === null) {
            return $this->malformed();
        }

        $key = $payload['idempotency_key'] ?? null;
        $orderId = $payload['order_id'] ?? null;

        if (! is_string($key) || $key === '' || ! is_string($orderId) || $orderId === '') {
            return new HttpResponse(422, [
                'message' => 'A notification requires an idempotency key and an order id.',
            ]);
        }

        $refused = $this->refuse('notifications');

        if ($refused !== null) {
            return $refused;
        }

        $mode = $this->ledger->mode('notifications');

        if ($mode === 'slow') {
            $this->wait('notifications');
        }

        $result = $this->ledger->notification($key, $orderId);

        if ($mode === 'response_lost') {
            $this->wait('notifications');
        }

        return new HttpResponse($result['created'] ? 201 : 200, [
            'provider_reference' => $result['row']['provider_reference'],
            'status' => $result['row']['status'],
            'replayed' => ! $result['created'],
        ]);
    }

    /**
     * Change one provider mode.
     *
     * Accepted modes are normal, slow, unavailable, rate_limited, fail_first,
     * malformed, and response_lost.
     */
    private function configure(string $provider, string $body): HttpResponse
    {
        $payload = $this->decode($body);

        if ($payload === null) {
            return $this->malformed();
        }

        $mode = $payload['mode'] ?? null;
        $delay = $payload['delay_ms'] ?? 5000;
        $retryAfter = $payload['retry_after_seconds'] ?? 30;
        $failCount = $payload['fail_count'] ?? 0;
        $malformedKind = $payload['malformed_kind'] ?? 'invalid_json';

        if (! is_string($mode) || ! in_array($mode, Ledger::MODES, true)) {
            return new HttpResponse(422, [
                'message' => 'The provider mode must be normal, slow, unavailable, rate_limited, fail_first, malformed, or response_lost.',
            ]);
        }

        if (! is_int($delay) || $delay < 0 || $delay > 120000) {
            return new HttpResponse(422, [
                'message' => 'The delay must be a whole number of milliseconds from 0 through 120000.',
            ]);
        }

        if (! is_int($retryAfter) || $retryAfter < 1 || $retryAfter > 120) {
            return new HttpResponse(422, [
                'message' => 'Retry-After must be a whole number of seconds from 1 through 120.',
            ]);
        }

        if ($mode === 'fail_first' && (! is_int($failCount) || $failCount < 1 || $failCount > 20)) {
            return new HttpResponse(422, [
                'message' => 'Fail-first mode requires a failure count from 1 through 20.',
            ]);
        }

        if (! is_int($failCount)) {
            $failCount = 0;
        }

        if (! in_array($malformedKind, ['invalid_json', 'missing_fields'], true)) {
            return new HttpResponse(422, [
                'message' => 'The malformed response must be invalid_json or missing_fields.',
            ]);
        }

        $remaining = $mode === 'fail_first' ? $failCount : 0;
        $this->ledger->configure($provider, $mode, $delay, $retryAfter, $remaining, $malformedKind);

        return new HttpResponse(200, [
            'provider' => $provider,
            'mode' => $mode,
            'delay_ms' => $delay,
            'retry_after_seconds' => $retryAfter,
            'fail_remaining' => $remaining,
            'malformed_kind' => $malformedKind,
            'message' => $this->modeMessage($mode),
        ]);
    }

    /**
     * Queue payment webhook deliveries. The worker signs them when it sends them.
     */
    private function enqueueWebhooks(string $body): HttpResponse
    {
        $payload = $this->decode($body);

        if ($payload === null) {
            return $this->malformed();
        }

        $deliveries = $payload['deliveries'] ?? null;

        if (! is_array($deliveries) || $deliveries === [] || count($deliveries) > 10) {
            return new HttpResponse(422, [
                'message' => 'Provide from 1 through 10 webhook deliveries.',
            ]);
        }

        $queued = [];
        $now = time();
        $prepared = [];

        foreach ($deliveries as $delivery) {
            if (! is_array($delivery)) {
                return new HttpResponse(422, [
                    'message' => 'Each webhook delivery must be an object.',
                ]);
            }

            $built = $this->webhookBody($delivery);

            if ($built === null) {
                return new HttpResponse(422, [
                    'message' => 'A payment webhook needs an event id, a version, payment.succeeded or payment.failed, an idempotency key, a provider reference, a non-negative amount in cents, and the USD currency.',
                ]);
            }

            $delay = $delivery['delay_seconds'] ?? 0;

            if (! is_int($delay) || $delay < 0 || $delay > 120) {
                return new HttpResponse(422, [
                    'message' => 'Webhook delay must be a whole number of seconds from 0 through 120.',
                ]);
            }

            $prepared[] = [
                'event_id' => $built['event_id'],
                'body' => $built['body'],
                'version' => $built['version'],
                'delay' => $delay,
            ];
        }

        foreach ($prepared as $delivery) {
            $id = $this->ledger->enqueueWebhook('payments', $delivery['event_id'], $delivery['body'], $now + $delivery['delay']);
            $queued[] = [
                'id' => $id,
                'event_id' => $delivery['event_id'],
                'version' => $delivery['version'],
                'delay_seconds' => $delivery['delay'],
            ];
        }

        return new HttpResponse(202, [
            'queued' => count($queued),
            'deliveries' => $queued,
            'message' => 'Webhook deliveries were queued. The simulator worker signs and sends them.',
        ]);
    }

    /**
     * Build the exact JSON body that will be signed later.
     *
     * @param  array<string, mixed>  $delivery
     * @return array{event_id: string, version: int, body: string}|null
     */
    private function webhookBody(array $delivery): ?array
    {
        $eventId = $delivery['event_id'] ?? null;
        $type = $delivery['event_type'] ?? null;
        $version = $delivery['version'] ?? null;
        $key = $delivery['idempotency_key'] ?? null;
        $reference = $delivery['provider_reference'] ?? null;
        $amount = $delivery['amount_cents'] ?? null;
        $currency = $delivery['currency'] ?? null;

        if (! is_string($eventId) || $eventId === '' || strlen($eventId) > 128) {
            return null;
        }

        if (! in_array($type, ['payment.succeeded', 'payment.failed'], true)) {
            return null;
        }

        if (! is_int($version) || $version < 1) {
            return null;
        }

        if (! is_string($key) || $key === '' || ! is_string($reference) || $reference === '') {
            return null;
        }

        if (! is_int($amount) || $amount < 0 || $currency !== 'USD') {
            return null;
        }

        $document = [
            'id' => $eventId,
            'type' => $type,
            'version' => $version,
            'data' => [
                'idempotency_key' => $key,
                'provider_reference' => $reference,
                'amount_cents' => $amount,
                'currency' => 'USD',
            ],
        ];

        return [
            'event_id' => $eventId,
            'version' => $version,
            'body' => json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Refuse a request that must not create a side effect.
     *
     * Fail-first consumes one counted failure. Malformed answers without a ledger row.
     */
    private function refuse(string $provider): ?HttpResponse
    {
        $mode = $this->ledger->mode($provider);

        if ($mode === 'fail_first' && $this->ledger->takeFailure($provider)) {
            return new HttpResponse(503, [
                'message' => 'The provider failed this attempt. It recovers after the remaining counted failures.',
            ]);
        }

        if ($mode === 'malformed') {
            return $this->malformedResponse($provider);
        }

        return $this->blocked($provider);
    }

    /**
     * Answer with invalid JSON or a JSON object that omits required fields.
     */
    private function malformedResponse(string $provider): HttpResponse
    {
        if ($this->ledger->malformedKind($provider) === 'missing_fields') {
            return new HttpResponse(200, [
                'message' => 'The provider response is intentionally missing required fields.',
            ]);
        }

        return new HttpResponse(200, [], [], '{');
    }

    /**
     * Refuse a request that must not create a side effect.
     */
    private function blocked(string $provider): ?HttpResponse
    {
        $mode = $this->ledger->mode($provider);

        if ($mode === 'unavailable') {
            return new HttpResponse(503, [
                'message' => 'The provider is unavailable.',
            ]);
        }

        if ($mode === 'rate_limited') {
            return new HttpResponse(429, [
                'message' => 'The provider is rate limited. Retry after the indicated delay.',
            ], [
                'Retry-After' => (string) $this->ledger->retryAfterSeconds($provider),
            ]);
        }

        return null;
    }

    /**
     * English confirmation for a mode change.
     */
    private function modeMessage(string $mode): string
    {
        return match ($mode) {
            'normal' => 'The provider returned to normal mode.',
            'slow' => 'The provider will wait before committing each request.',
            'unavailable' => 'The provider will answer 503 and store no side effect.',
            'rate_limited' => 'The provider will answer 429 and store no side effect.',
            'fail_first' => 'The provider will fail a counted number of requests, then recover.',
            'malformed' => 'The provider will answer with an unusable body and store no side effect.',
            'response_lost' => 'The provider will store the effect, then wait before answering.',
            default => 'The provider mode was updated.',
        };
    }

    /**
     * Wait without aborting when the caller disconnects.
     *
     * Slow mode calls this before the ledger write. Response-lost mode calls
     * it after the write so a lookup during the wait can find the effect.
     */
    private function wait(string $provider): void
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return;
        }

        ignore_user_abort(true);
        $this->sleeper->sleepMilliseconds($this->ledger->delayMilliseconds($provider));
    }

    /**
     * Run a control action when the internal token matches.
     *
     * @param  array<string, string>  $headers
     * @param  callable(): HttpResponse  $action
     */
    private function authorized(array $headers, callable $action): HttpResponse
    {
        $token = $this->header($headers, 'x-internal-token');

        if ($this->internalToken === '' || $token === null || ! hash_equals($this->internalToken, $token)) {
            return new HttpResponse(401, [
                'message' => 'The internal token is missing or invalid.',
            ]);
        }

        return $action();
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $header => $value) {
            if (strtolower($header) === $name) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $body): ?array
    {
        if (trim($body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function malformed(): HttpResponse
    {
        return new HttpResponse(400, [
            'message' => 'The request body must be a JSON object.',
        ]);
    }
}
