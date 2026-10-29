<?php

namespace Tests\Feature;

use App\Domain\Payments\PaymentState;
use App\Jobs\ProcessPayment;
use App\Models\OrderEvent;
use App\Models\PaymentOperation;
use App\Models\Product;
use App\Models\User;
use App\Support\Resilience\CircuitBreaker;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_open_circuit_does_not_call_the_provider_and_a_probe_can_recover(): void
    {
        config(['resilience.coordination.circuit.failure_threshold' => 2]);
        $phase = 'down';
        $paymentCalls = 0;

        Http::fake(function (Request $request) use (&$phase, &$paymentCalls) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/payments') {
                $paymentCalls++;

                if ($phase === 'down') {
                    return Http::response(['message' => 'The payment provider is unavailable.'], 503);
                }

                return Http::response([
                    'provider_reference' => 'pay_probe',
                    'status' => 'succeeded',
                ], 201);
            }

            return $this->quietProvider($path);
        });

        $orderId = $this->placeOrder('circuit-key-01');
        $payment = PaymentOperation::query()->where('order_id', $orderId)->first();

        $this->assertNotNull($payment);
        $this->assertSame(PaymentState::Pending, $payment->state);
        $this->assertSame(2, $payment->attempt_count);
        $this->assertSame(2, $paymentCalls);
        $this->assertSame('open', $this->app->make(CircuitBreaker::class)->state('payments', 'charge'));
        $this->assertDatabaseHas('order_events', [
            'order_id' => $orderId,
            'message' => 'The provider circuit is open. Another attempt was scheduled without calling the provider.',
        ]);

        dispatch(new ProcessPayment($payment->id));
        $this->assertSame(2, $paymentCalls);

        $phase = 'up';
        $this->app->make(CircuitBreaker::class)->expireOpenWindow('payments', 'charge');
        dispatch(new ProcessPayment($payment->id));

        $payment->refresh();
        $this->assertSame(PaymentState::Succeeded, $payment->state);
        $this->assertSame(3, $paymentCalls);
        $this->assertSame('closed', $this->app->make(CircuitBreaker::class)->state('payments', 'charge'));
    }

    public function test_a_provider_retry_after_is_recorded_without_a_request_storm(): void
    {
        $paymentCalls = 0;

        Http::fake(function (Request $request) use (&$paymentCalls) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/payments') {
                $paymentCalls++;

                if ($paymentCalls === 1) {
                    return Http::response([
                        'message' => 'The provider is rate limited. Retry after the indicated delay.',
                    ], 429, ['Retry-After' => '45']);
                }

                return Http::response([
                    'provider_reference' => 'pay_after_wait',
                    'status' => 'succeeded',
                ], 201);
            }

            return $this->quietProvider($path);
        });

        $orderId = $this->placeOrder('retry-after-01');

        $this->assertSame(2, $paymentCalls);
        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Succeeded->value,
        ]);

        $event = OrderEvent::query()
            ->where('order_id', $orderId)
            ->where('message', 'The provider asked us to wait before another payment attempt.')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(45, $event->context['delay_seconds'] ?? null);
    }

    public function test_an_unavailable_quote_reuses_an_unexpired_quote_and_blocks_a_new_destination(): void
    {
        $quotes = 0;

        Http::fake(function (Request $request) use (&$quotes) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path !== '/shipping/quotes') {
                return Http::response(['message' => 'Unexpected provider call.'], 500);
            }

            $quotes++;

            if ($quotes === 1) {
                return Http::response([
                    'provider_reference' => 'quo_saved',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                    'status' => 'quoted',
                ], 201);
            }

            return Http::response(['message' => 'The provider is unavailable.'], 503);
        });

        $user = User::factory()->create();

        $first = $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertCreated();

        $second = $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertOk();

        $second->assertJsonPath('reused', true)
            ->assertJsonPath('quote_id', $first->json('quote_id'))
            ->assertJsonPath('amount_display', 'USD 7.50')
            ->assertJsonPath('currency', 'USD');

        $this->assertIsString($second->json('age_display'));
        $this->assertNotSame('', $second->json('expires_at_display'));
        $this->assertSame(2, $quotes);

        $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Porto',
            'country_code' => 'PT',
        ])->assertStatus(503)
            ->assertJsonPath('message', 'A shipping quote is unavailable right now. You can save a draft, but the order cannot be confirmed without a valid quote.');

        $product = Product::factory()->create();
        $this->actingAs($user)->postJson('/api/orders/drafts', [
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertCreated();
    }

    public function test_an_expired_quote_is_not_reused_and_a_draft_does_not_charge(): void
    {
        $quotes = 0;

        Http::fake(function (Request $request) use (&$quotes) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path !== '/shipping/quotes') {
                return Http::response(['message' => 'Unexpected provider call.'], 500);
            }

            $quotes++;

            if ($quotes === 1) {
                return Http::response([
                    'provider_reference' => 'quo_old',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                    'status' => 'quoted',
                ], 201);
            }

            return Http::response(['message' => 'The provider is unavailable.'], 503);
        });

        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertCreated();

        $this->travel(16)->minutes();

        $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertStatus(503);

        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/shipping/quotes') {
                return Http::response(['message' => 'The provider is unavailable.'], 503);
            }

            return Http::response(['message' => 'Unexpected provider call.'], 500);
        });

        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 500]);

        $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertStatus(503);

        $this->actingAs($user)->postJson('/api/orders/drafts', [
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('status', 'draft');

        $this->assertDatabaseCount('payment_operations', 0);
    }

    public function test_inbound_requests_are_limited_per_user(): void
    {
        config(['resilience.inbound.per_minute' => 2]);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/products')->assertOk();
        $this->actingAs($user)->getJson('/api/products')->assertOk();
        $this->actingAs($user)->getJson('/api/products')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Too many requests. Try again shortly.');
    }

    public function test_manual_redispatch_keeps_the_payment_identity(): void
    {
        $calls = 0;
        $keys = [];

        Http::fake(function (Request $request) use (&$calls, &$keys) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/payments') {
                $calls++;
                $body = $request->data();
                $keys[] = $body['idempotency_key'] ?? null;

                if ($calls <= 3) {
                    return Http::response(['message' => 'The payment provider is unavailable.'], 503);
                }

                return Http::response([
                    'provider_reference' => 'pay_manual',
                    'status' => 'succeeded',
                ], 201);
            }

            return $this->quietProvider($path);
        });

        $orderId = $this->placeOrder('redispatch-key-1');
        $payment = PaymentOperation::query()->where('order_id', $orderId)->first();

        $this->assertNotNull($payment);
        $this->assertSame(PaymentState::NeedsReview, $payment->state);
        $originalKey = $payment->idempotency_key;

        $this->artisan('operations:redispatch', [
            'operation' => 'payment',
            'id' => $payment->id,
        ])->assertSuccessful();

        $payment->refresh();
        $this->assertSame(PaymentState::Succeeded, $payment->state);
        $this->assertSame($originalKey, $payment->idempotency_key);
        $this->assertSame([$originalKey, $originalKey, $originalKey, $originalKey], $keys);
    }

    private function placeOrder(string $idempotencyKey): string
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 1000]);
        $quoteId = $this->actingAs($user)->postJson('/api/shipping/quotes', [
            'city' => 'Lisbon',
            'country_code' => 'PT',
        ])->assertCreated()->json('quote_id');

        $this->assertIsString($quoteId);

        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => $idempotencyKey])->assertAccepted()->json('order_id');

        $this->assertIsString($orderId);

        return $orderId;
    }

    private function quietProvider(mixed $path): PromiseInterface
    {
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
    }
}
