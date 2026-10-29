<?php

namespace Tests\Feature;

use App\Domain\Payments\PaymentState;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PaymentOperation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_from_the_order_list(): void
    {
        $this->get('/orders')->assertRedirect(route('login'));
    }

    public function test_the_order_list_is_empty_for_a_new_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/Index')
                ->has('orders', 0));
    }

    public function test_a_confirmed_order_pays_ships_and_records_a_notification(): void
    {
        $this->fakeProviders();
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 2499, 'currency' => 'USD']);

        $quoteId = $this->quote($user);

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ], ['Idempotency-Key' => 'order-key-001']);

        $response->assertAccepted()
            ->assertJsonPath('status', 'placed');

        $orderId = $response->json('order_id');
        $this->assertIsString($orderId);

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Succeeded->value,
            'amount_cents' => 2499 * 2 + 750,
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $orderId,
            'state' => 'created',
        ]);
        $this->assertDatabaseHas('notifications', [
            'order_id' => $orderId,
            'state' => 'sent',
        ]);
        $this->assertSame(3, OutboxMessage::query()->where('state', 'published')->count());

        $this->actingAs($user)
            ->getJson('/api/orders/'.$orderId)
            ->assertOk()
            ->assertJsonPath('progress_label', 'Completed')
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('total_display', 'USD 57.48');

        $this->actingAs($user)
            ->getJson('/api/orders/'.$orderId.'/timeline')
            ->assertOk()
            ->assertJsonFragment(['message' => 'Payment succeeded.'])
            ->assertJsonFragment(['message' => 'Notification recorded.']);
    }

    public function test_the_same_idempotency_key_and_payload_replay_one_order(): void
    {
        $this->fakeProviders();
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);
        $payload = [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ];

        $first = $this->actingAs($user)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'same-key-01']);
        $second = $this->actingAs($user)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'same-key-01']);

        $first->assertAccepted();
        $second->assertAccepted()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('order_id', $first->json('order_id'));

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, PaymentOperation::query()->count());
    }

    public function test_the_same_idempotency_key_with_a_different_payload_conflicts(): void
    {
        $this->fakeProviders();
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);

        $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'same-key-02'])->assertAccepted();

        $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ], ['Idempotency-Key' => 'same-key-02'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This Idempotency-Key was already used with a different request payload.');

        $this->assertSame(1, Order::query()->count());
    }

    public function test_confirmation_requires_an_idempotency_key_and_a_real_quote(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => '6f1b1b1b-1b1b-4b1b-8b1b-1b1b1b1b1b1b',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', 'The Idempotency-Key header is required.');

        $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => '6f1b1b1b-1b1b-4b1b-8b1b-1b1b1b1b1b1b',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'missing-quote'])->assertUnprocessable();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_payment_timeout_is_unknown_and_does_not_create_a_shipment(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/shipping/quotes') {
                return Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                    'status' => 'quoted',
                ], 201);
            }

            if ($path === '/payments') {
                throw new ConnectionException('The payment provider timed out.');
            }

            return Http::response(['message' => 'This call was not expected.'], 500);
        });

        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'timeout-key-1']);

        $response->assertAccepted();
        $orderId = $response->json('order_id');

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Unknown->value,
        ]);
        $this->assertDatabaseMissing('shipments', [
            'order_id' => $orderId,
        ]);
        $this->assertDatabaseHas('order_events', [
            'order_id' => $orderId,
            'message' => 'Payment confirmation pending.',
        ]);

        $this->actingAs($user)
            ->get('/orders/'.$orderId)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/Show')
                ->where('order.progress_label', 'Payment confirmation pending'));
    }

    public function test_two_unavailable_payments_then_succeed_within_the_attempt_budget(): void
    {
        $paymentCalls = 0;

        Http::fake(function (Request $request) use (&$paymentCalls) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/payments') {
                $paymentCalls++;

                if ($paymentCalls <= 2) {
                    return Http::response(['message' => 'The payment provider is unavailable.'], 503);
                }

                return Http::response([
                    'provider_reference' => 'pay_after_retry',
                    'status' => 'succeeded',
                ], 201);
            }

            return match ($path) {
                '/shipping/quotes' => Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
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
                default => Http::response(['message' => 'This call was not expected.'], 500),
            };
        });

        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);

        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'two-503-key'])->assertAccepted()->json('order_id');

        $this->assertSame(3, $paymentCalls);
        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Succeeded->value,
            'attempt_count' => 3,
            'provider_reference' => 'pay_after_retry',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $orderId,
            'state' => 'created',
        ]);
    }

    public function test_a_shipment_timeout_keeps_the_paid_order_and_stops_after_the_budget(): void
    {
        $shipmentCalls = 0;

        Http::fake(function (Request $request) use (&$shipmentCalls) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/shipments') {
                $shipmentCalls++;

                throw new ConnectionException('The shipping provider timed out.');
            }

            return match ($path) {
                '/shipping/quotes' => Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                ], 201),
                '/payments' => Http::response([
                    'provider_reference' => 'pay_test',
                    'status' => 'succeeded',
                ], 201),
                default => Http::response(['message' => 'This call was not expected.'], 500),
            };
        });

        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);

        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'ship-timeout-key'])->assertAccepted()->json('order_id');

        $this->assertSame(3, $shipmentCalls);
        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Succeeded->value,
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $orderId,
            'state' => 'needs_review',
            'attempt_count' => 3,
        ]);

        $this->actingAs($user)
            ->get('/orders/'.$orderId)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('orders/Show')
                ->where('order.progress_label', 'Delivery scheduling delayed'));
    }

    public function test_a_declined_payment_is_not_stored_as_unknown(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/shipping/quotes') {
                return Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                ], 201);
            }

            if ($path === '/payments') {
                return Http::response(['message' => 'The payment was declined.'], 422);
            }

            return Http::response(['message' => 'This call was not expected.'], 500);
        });

        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);

        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'decline-key-1'])->json('order_id');

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => PaymentState::Failed->value,
        ]);
        $this->assertDatabaseHas('order_events', [
            'message' => 'The payment was declined.',
        ]);
    }

    public function test_a_notification_failure_keeps_the_payment_and_shipment(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                '/shipping/quotes' => Http::response([
                    'provider_reference' => 'quo_test',
                    'amount_cents' => 750,
                    'currency' => 'USD',
                ], 201),
                '/payments' => Http::response([
                    'provider_reference' => 'pay_test',
                    'status' => 'succeeded',
                ], 201),
                '/shipments' => Http::response([
                    'provider_reference' => 'shp_test',
                    'status' => 'created',
                ], 201),
                '/notifications' => Http::response(['message' => 'The notification provider is unavailable.'], 503),
                default => Http::response(['message' => 'This call was not expected.'], 500),
            };
        });

        $user = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($user);

        $orderId = $this->actingAs($user)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'notify-key-01'])->json('order_id');

        $this->assertDatabaseHas('payment_operations', [
            'order_id' => $orderId,
            'state' => 'succeeded',
        ]);
        $this->assertDatabaseHas('shipments', [
            'order_id' => $orderId,
            'state' => 'created',
        ]);
        $this->assertDatabaseHas('notifications', [
            'order_id' => $orderId,
            'state' => 'failed',
        ]);
        $this->assertDatabaseHas('order_events', [
            'message' => 'Notification could not be delivered. Payment and shipment were not changed.',
        ]);
    }

    public function test_a_draft_does_not_create_a_payment(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['price_cents' => 1299]);

        $this->actingAs($user)->postJson('/api/orders/drafts', [
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('status', 'draft');

        $this->assertSame(0, PaymentOperation::query()->count());
        $this->assertDatabaseHas('orders', [
            'status' => 'draft',
            'shipping_cents' => 0,
            'total_cents' => 1299,
        ]);
    }

    public function test_a_user_cannot_view_another_users_order(): void
    {
        $this->fakeProviders();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $product = Product::factory()->create();
        $quoteId = $this->quote($owner);

        $orderId = $this->actingAs($owner)->postJson('/api/orders', [
            'quote_id' => $quoteId,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ], ['Idempotency-Key' => 'owner-key-001'])->json('order_id');

        $this->actingAs($other)->getJson('/api/orders/'.$orderId)->assertForbidden();
        $this->actingAs($other)->get('/orders/'.$orderId)->assertForbidden();
    }

    public function test_active_products_are_listed_with_usd_prices(): void
    {
        $user = User::factory()->create();
        Product::factory()->create(['name' => 'Field notebook', 'price_cents' => 2499, 'is_active' => true]);
        Product::factory()->create(['name' => 'Hidden item', 'is_active' => false]);

        $this->actingAs($user)
            ->getJson('/api/products')
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'Field notebook',
                'price_cents' => 2499,
                'currency' => 'USD',
                'price_display' => 'USD 24.99',
            ])
            ->assertJsonMissing(['name' => 'Hidden item']);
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

    private function fakeProviders(): void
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
}
