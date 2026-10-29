<?php

namespace Tests\Feature;

use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\ChargePayment;
use App\Domain\Payments\PaymentState;
use App\Domain\Payments\ReconcilePayments;
use App\Domain\Payments\RecoverOperationLeases;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PaymentOperation;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Outbox\OutboxState;
use App\Outbox\PublishOutboxMessages;
use App\Webhooks\ScanWebhookInbox;
use App\Webhooks\WebhookSignature;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class ReliableDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_republishing_an_outbox_event_does_not_charge_again(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $order = $this->order($user);
        $payment = PaymentOperation::query()->create([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'state' => PaymentState::Pending,
            'amount_cents' => $order->total_cents,
            'currency' => 'USD',
        ]);
        $message = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => $payment->id],
            'state' => OutboxState::Pending,
        ]);
        DB::table('outbox_consumptions')->insert([
            'outbox_message_id' => $message->id,
            'consumed_at' => now(),
        ]);

        app(ChargePayment::class)->handle($payment->id, $message->id);

        Http::assertNothingSent();
        $this->assertSame(PaymentState::Pending, $payment->refresh()->state);
    }

    public function test_an_order_is_persisted_when_the_queue_is_unavailable(): void
    {
        $this->fakeNormalProviders();
        $original = $this->pauseQueue();

        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 1000, 'currency' => 'USD']);
        $quoteId = $this->quote($user);

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'redis-down-order']);

        $response->assertAccepted();
        $orderId = $response->json('order_id');
        $this->assertIsString($orderId);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'placed']);
        $this->assertDatabaseHas('outbox_messages', [
            'type' => 'orders.placed',
            'state' => OutboxState::Pending->value,
        ]);

        $this->app->instance(Dispatcher::class, $original);
        $this->travel(6)->seconds();
        app(PublishOutboxMessages::class)->publish();

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Succeeded->value,
        ]);
    }

    public function test_an_expired_payment_lease_becomes_unknown_without_another_charge(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user);
        $payment = PaymentOperation::query()->create([
            'order_id' => $order->id,
            'idempotency_key' => (string) Str::uuid(),
            'state' => PaymentState::Processing,
            'amount_cents' => $order->total_cents,
            'currency' => 'USD',
            'attempt_count' => 1,
            'lease_expires_at' => now()->subMinute(),
        ]);

        $recovered = app(RecoverOperationLeases::class)->recover();

        $this->assertSame(1, $recovered);
        $this->assertSame(PaymentState::Unknown, $payment->refresh()->state);
        $this->assertSame(0, Shipment::query()->count());
        $this->assertDatabaseHas('order_events', [
            'message' => 'Payment processing was interrupted. Confirmation is pending.',
        ]);
    }

    public function test_reconciliation_confirms_one_charge_after_a_lost_response(): void
    {
        $this->fakeLostPayment();
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 1500, 'currency' => 'USD']);
        $quoteId = $this->quote($user);
        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'lost-response-01'])->assertAccepted()->json('order_id');

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Unknown->value,
        ]);
        $this->assertSame(0, Shipment::query()->count());

        $changed = app(ReconcilePayments::class)->reconcile();
        app(ReconcilePayments::class)->reconcile();

        $this->assertSame(1, $changed);
        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Succeeded->value,
            'provider_reference' => 'pay_lookup',
        ]);
        $this->assertSame(1, Shipment::query()->where('order_id', $orderId)->count());
        $this->assertSame(1, DB::table('integration_attempts')->where('operation', 'payments.charge')->count());
        $this->assertSame(1, DB::table('integration_attempts')->where('operation', 'payments.lookup')->count());
    }

    public function test_a_missing_charge_needs_review_after_the_deadline(): void
    {
        $this->fakeLostPayment('missing');
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 800, 'currency' => 'USD']);
        $quoteId = $this->quote($user);
        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'review-deadline-01'])->assertAccepted()->json('order_id');

        $this->travel(16)->minutes();

        app(ReconcilePayments::class)->reconcile();

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::NeedsReview->value,
        ]);
        $this->assertSame(0, Shipment::query()->count());
    }

    public function test_a_lookup_timeout_after_the_deadline_stays_unknown(): void
    {
        $this->fakeLostPayment('timeout');
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 800, 'currency' => 'USD']);
        $quoteId = $this->quote($user);
        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'lookup-timeout-01'])->assertAccepted()->json('order_id');

        $this->travel(16)->minutes();

        $changed = app(ReconcilePayments::class)->reconcile();

        $this->assertSame(0, $changed);
        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Unknown->value,
        ]);
    }

    public function test_five_duplicate_webhooks_have_one_effect(): void
    {
        $payment = $this->unknownPayment('duplicate-webhook-01');
        $body = $this->paymentWebhookBody($payment, 'evt_paid_once', 'payment.succeeded', 2);

        $statuses = [];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $statuses[] = $this->postWebhook($body)->status();
        }

        $this->assertSame([202, 200, 200, 200, 200], $statuses);
        $this->assertSame(1, WebhookEvent::query()->count());
        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);
        $this->assertSame(1, Shipment::query()->where('order_id', $payment->order_id)->count());
        $this->assertSame(1, DB::table('order_events')->where('type', 'payment.succeeded')->count());
    }

    public function test_an_older_webhook_does_not_regress_success(): void
    {
        $payment = $this->unknownPayment('out-of-order-webhook');
        $success = $this->paymentWebhookBody($payment, 'evt_paid_v2', 'payment.succeeded', 2);
        $failure = $this->paymentWebhookBody($payment, 'evt_failed_v1', 'payment.failed', 1);

        $this->postWebhook($success)->assertAccepted();
        $this->postWebhook($failure)->assertAccepted();

        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);
        $this->assertSame(2, $payment->event_version);
        $this->assertSame(0, DB::table('order_events')->where('type', 'payment.failed')->count());
    }

    public function test_an_invalid_signature_is_rejected_without_processing(): void
    {
        $payment = $this->unknownPayment('bad-signature');
        $body = $this->paymentWebhookBody($payment, 'evt_bad', 'payment.succeeded', 1);

        $this->call('POST', '/api/webhooks/payments', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) now()->getTimestamp(),
            'HTTP_X_WEBHOOK_SIGNATURE' => 'not-a-valid-signature',
        ], content: $body)
            ->assertUnauthorized()
            ->assertJsonPath('message', 'The webhook signature is invalid.');

        $this->assertSame(0, WebhookEvent::query()->count());
        $this->assertSame(PaymentState::Unknown, $payment->refresh()->state);
    }

    public function test_a_webhook_is_stored_when_the_queue_is_unavailable_and_the_scanner_recovers_it(): void
    {
        $payment = $this->unknownPayment('webhook-redis-down');
        $original = $this->pauseQueue();

        $body = $this->paymentWebhookBody($payment, 'evt_recover', 'payment.succeeded', 1);
        $this->postWebhook($body)->assertAccepted();

        $this->assertDatabaseHas('webhook_events', [
            'external_id' => 'evt_recover',
            'state' => 'pending',
        ]);
        $this->assertSame(PaymentState::Unknown, $payment->refresh()->state);

        $this->app->instance(Dispatcher::class, $original);
        $dispatched = app(ScanWebhookInbox::class)->scan();

        $this->assertSame(1, $dispatched);
        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);
        $this->assertDatabaseHas('webhook_events', [
            'external_id' => 'evt_recover',
            'state' => 'processed',
        ]);
    }

    private function unknownPayment(string $idempotencyKey): PaymentOperation
    {
        $this->fakeLostPayment();
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 1200, 'currency' => 'USD']);
        $quoteId = $this->quote($user);
        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => $idempotencyKey])->assertAccepted()->json('order_id');

        $payment = PaymentOperation::query()->where('order_id', $orderId)->first();
        $this->assertInstanceOf(PaymentOperation::class, $payment);
        $this->assertSame(PaymentState::Unknown, $payment->state);

        return $payment;
    }

    private function paymentWebhookBody(PaymentOperation $payment, string $id, string $type, int $version): string
    {
        return (string) json_encode([
            'id' => $id,
            'type' => $type,
            'version' => $version,
            'data' => [
                'idempotency_key' => $payment->idempotency_key,
                'provider_reference' => 'pay_webhook',
                'amount_cents' => $payment->amount_cents,
                'currency' => 'USD',
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function postWebhook(string $body): TestResponse
    {
        $secret = config('resilience.webhooks.secrets.payments');
        $this->assertIsString($secret);
        $timestamp = (string) now()->getTimestamp();
        $signature = app(WebhookSignature::class)->sign($secret, $body, $timestamp);

        return $this->call('POST', '/api/webhooks/payments', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
        ], content: $body);
    }

    private function quote(User $user): string
    {
        $quoteId = $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertCreated()->json('quote_id');
        $this->assertIsString($quoteId);

        return $quoteId;
    }

    private function order(User $user): Order
    {
        return Order::query()->create([
            'user_id' => $user->id,
            'status' => OrderStatus::Placed,
            'currency' => 'USD',
            'subtotal_cents' => 1000,
            'shipping_cents' => 750,
            'total_cents' => 1750,
            'destination_city' => 'Lisbon',
            'destination_country_code' => 'PT',
            'correlation_id' => (string) Str::uuid(),
        ]);
    }

    private function fakeNormalProviders(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                '/shipping/quotes' => Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                    'status' => 'quoted',
                ], 201),
                '/payments' => Http::response([
                    'provider_reference' => 'pay_test',
                    'status' => 'succeeded',
                    'amount_cents' => 1,
                    'currency' => 'USD',
                ], 201),
                '/shipments' => Http::response([
                    'provider_reference' => 'shp_test',
                    'status' => 'created',
                ], 201),
                '/notifications' => Http::response([
                    'provider_reference' => 'ntf_test',
                    'status' => 'sent',
                ], 201),
                default => Http::response(['message' => 'Unexpected provider call.'], 500),
            };
        });
    }

    private function pauseQueue(): Dispatcher
    {
        $original = $this->app->make(Dispatcher::class);
        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('Redis is unavailable.'));
        $this->app->instance(Dispatcher::class, $dispatcher);

        return $original;
    }

    private function fakeLostPayment(string $lookup = 'succeeded'): void
    {
        Http::fake(function (Request $request) use ($lookup) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'GET' && is_string($path) && str_contains($path, '/payments/by-key/')) {
                if ($lookup === 'missing') {
                    return Http::response([
                        'message' => 'No payment is stored for that idempotency key.',
                    ], 404);
                }

                if ($lookup === 'timeout') {
                    throw new ConnectionException('timed out');
                }

                return Http::response([
                    'provider_reference' => 'pay_lookup',
                    'status' => 'succeeded',
                    'amount_cents' => 1,
                    'currency' => 'USD',
                ], 200);
            }

            if ($path === '/payments') {
                throw new ConnectionException('timed out');
            }

            return match ($path) {
                '/shipping/quotes' => Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                    'status' => 'quoted',
                ], 201),
                '/shipments' => Http::response([
                    'provider_reference' => 'shp_test',
                    'status' => 'created',
                ], 201),
                '/notifications' => Http::response([
                    'provider_reference' => 'ntf_test',
                    'status' => 'sent',
                ], 201),
                default => Http::response(['message' => 'Unexpected provider call.'], 500),
            };
        });
    }
}
