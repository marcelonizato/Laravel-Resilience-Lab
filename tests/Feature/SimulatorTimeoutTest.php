<?php

namespace Tests\Feature;

use App\Domain\Payments\ReconcilePayments;
use App\Models\PaymentOperation;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Proves a payment timeout against the running simulator, not a fake HTTP client.
 *
 * The test skips when this process cannot reach the simulator container.
 */
class SimulatorTimeoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_slow_payment_becomes_unknown_while_the_ledger_keeps_one_charge(): void
    {
        Http::allowStrayRequests();

        try {
            $health = Http::timeout(2)->connectTimeout(1)->get('http://provider-simulator/health');
        } catch (ConnectionException) {
            $this->markTestSkipped('The provider simulator is not reachable from this process.');
        }

        if (! $health->ok()) {
            $this->markTestSkipped('The provider simulator did not report healthy.');
        }

        config([
            'resilience.simulator.url' => 'http://provider-simulator',
            'resilience.http.connect_timeout' => 1,
            'resilience.http.timeout' => 1,
        ]);

        $token = config('resilience.simulator.token');
        $this->assertIsString($token);

        try {
            $this->control($token, 'POST', '/control/reset');
            $this->control($token, 'PUT', '/control/providers/payments', [
                'mode' => 'slow',
                'delay_ms' => 1500,
            ]);

            $user = User::factory()->create();
            $product = Product::factory()->create(['price_cents' => 1000, 'currency' => 'USD']);

            $quoteId = $this->actingAs($user)->postJson('/api/shipping/quotes', [
                'city' => 'Lisbon',
                'country_code' => 'PT',
            ])->assertCreated()->json('quote_id');

            $orderId = $this->actingAs($user)->postJson('/api/orders', [
                'quote_id' => $quoteId,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
            ], ['Idempotency-Key' => 'live-timeout-01'])->assertAccepted()->json('order_id');

            $this->assertDatabaseHas('payment_operations', [
                'order_id' => $orderId,
                'state' => 'unknown',
            ]);

            $paymentKey = PaymentOperation::query()->where('order_id', $orderId)->value('idempotency_key');
            $this->assertIsString($paymentKey);

            $lookup = null;
            $deadline = microtime(true) + 3;

            do {
                $lookup = Http::timeout(2)->connectTimeout(1)->get('http://provider-simulator/payments/by-key/'.$paymentKey);

                if ($lookup->ok()) {
                    break;
                }

                usleep(100000);
            } while (microtime(true) < $deadline);

            $this->assertNotNull($lookup);
            $this->assertTrue($lookup->ok(), 'The simulator ledger did not show the timed-out payment. Body: '.$lookup->body());
            $this->assertSame('succeeded', $lookup->json('status'));

            app(ReconcilePayments::class)->reconcile();

            $this->assertDatabaseHas('payment_operations', [
                'order_id' => $orderId,
                'state' => 'succeeded',
            ]);
            $this->assertSame(1, Shipment::query()->where('order_id', $orderId)->count());

            $ledger = Http::withHeaders([
                'X-Internal-Token' => $token,
            ])->timeout(2)->connectTimeout(1)->get('http://provider-simulator/control/ledger');
            $this->assertTrue($ledger->ok());
            $this->assertSame(1, $ledger->json('charges'));
        } finally {
            try {
                $this->control($token, 'POST', '/control/reset');
            } catch (ConnectionException) {
                // The simulator was only needed for this example. Leaving it dirty is reported by the test failure itself.
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function control(string $token, string $method, string $path, ?array $payload = null): void
    {
        $request = Http::withHeaders(['X-Internal-Token' => $token])
            ->acceptJson()
            ->timeout(3)
            ->connectTimeout(1);

        $response = $payload === null
            ? $request->send($method, 'http://provider-simulator'.$path)
            : $request->send($method, 'http://provider-simulator'.$path, ['json' => $payload]);

        $response->throw();
    }
}
