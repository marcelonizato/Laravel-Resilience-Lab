<?php

namespace Tests\Feature;

use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentState;
use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Models\HttpObservation;
use App\Models\IntegrationAttempt;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PaymentOperation;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Observability\JsonLogFormatter;
use App\Observability\ObservabilitySummary;
use App\Observability\OperationContext;
use App\Outbox\OutboxState;
use App\Support\Resilience\IntegrationGuard;
use App\Webhooks\WebhookState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class ObservabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_summary_uses_real_samples_and_hides_percentiles_until_enough_exist(): void
    {
        $order = $this->order();
        PaymentOperation::query()->create([
            'order_id' => $order->id,
            'idempotency_key' => 'payment-unknown',
            'state' => PaymentState::Unknown,
            'amount_cents' => 1750,
            'currency' => 'USD',
        ]);
        OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['order_id' => $order->id],
            'state' => OutboxState::Pending,
        ]);
        WebhookEvent::query()->create([
            'provider' => 'payments',
            'external_id' => 'evt-waiting',
            'event_type' => 'payment.succeeded',
            'event_version' => 1,
            'payload' => ['id' => 'evt-waiting'],
            'signature_timestamp' => (string) now()->getTimestamp(),
            'received_at' => now()->subSeconds(30),
            'state' => WebhookState::Pending,
        ]);

        foreach ([10, 20, 30, 40] as $duration) {
            $this->attempt($order, $duration, (string) Str::uuid());
        }

        $early = app(ObservabilitySummary::class)->collect();

        $this->assertSame(4, $early['provider_calls']['sample_count']);
        $this->assertNull($early['provider_calls']['latency_ms']['p50']);
        $this->assertNull($early['provider_calls']['latency_ms']['p95']);
        $this->assertFalse($early['provider_calls']['latency_ms']['sufficient_samples']);
        $this->assertSame(1, $early['unknown_payments']);
        $this->assertSame(1, $early['outbox']['pending']);
        $this->assertSame(1, $early['inbox']['pending']);
        $this->assertNotNull($early['inbox']['oldest_age_seconds']);
        $this->assertIsArray($early['queues']['items']);
        $this->assertStringNotContainsString($order->id, (string) json_encode($early));

        $this->attempt($order, 100, $operationId = (string) Str::uuid());
        $this->attempt($order, 80, $operationId);

        $summary = app(ObservabilitySummary::class)->collect();

        $this->assertSame(6, $summary['provider_calls']['sample_count']);
        $this->assertSame(1, $summary['provider_calls']['retry_count']);
        $this->assertSame(30, $summary['provider_calls']['latency_ms']['p50']);
        $this->assertSame(100, $summary['provider_calls']['latency_ms']['p95']);
        $this->assertStringNotContainsString($order->id, (string) json_encode($summary));
    }

    public function test_http_percentiles_require_the_configured_sample_count(): void
    {
        foreach ([10, 20, 30, 40, 100] as $duration) {
            HttpObservation::query()->create([
                'route_name' => 'api.products.index',
                'status_code' => $duration === 100 ? 503 : 200,
                'duration_ms' => $duration,
            ]);
        }

        $summary = app(ObservabilitySummary::class)->collect();

        $this->assertSame(5, $summary['http']['sample_count']);
        $this->assertSame(1, $summary['http']['error_count']);
        $this->assertSame(30, $summary['http']['latency_ms']['p50']);
        $this->assertSame(100, $summary['http']['latency_ms']['p95']);
    }

    public function test_an_open_circuit_is_reported_from_redis(): void
    {
        config([
            'resilience.coordination.circuit.failure_threshold' => 5,
            'resilience.coordination.circuit.open_seconds' => 30,
        ]);

        $guard = app(IntegrationGuard::class);
        $now = 1_700_000_000;
        $outage = new ProviderResult(ProviderOutcome::Transient, 503, 10, null, 'The provider returned a transient error.');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $admission = $guard->acquire('payments', 'charge', $now);
            $guard->observe($admission, $outage, $now);
            $guard->release($admission);
        }

        $summary = app(ObservabilitySummary::class)->collect();
        $charge = collect($summary['circuits']['items'])->firstWhere('operation', 'charge');

        $this->assertTrue($summary['circuits']['available']);
        $this->assertSame('open', $charge['state']);
        $this->assertSame(5, $charge['failures']);
    }

    public function test_correlation_is_propagated_and_cleared_for_the_next_worker_job(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
        ]);

        $this->actingAs($admin)
            ->withHeader('X-Correlation-Id', 'trace-1234')
            ->getJson('/api/products')
            ->assertOk()
            ->assertHeader('X-Correlation-Id', 'trace-1234');

        app(OperationContext::class)->replace([
            'correlation_id' => 'trace-1234',
            'order_id' => 'order-1',
            'provider' => 'payments',
            'attempt' => 2,
        ]);

        $path = storage_path('logs/observability-test-'.Str::uuid().'.log');
        config([
            'logging.channels.structured-test' => [
                'driver' => 'single',
                'path' => $path,
                'tap' => [JsonLogFormatter::class],
            ],
        ]);

        Log::channel('structured-test')->info('provider.call', [
            'operation' => 'payments.charge',
        ]);

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded);
        $this->assertSame('provider.call', $decoded['message']);
        $this->assertSame('trace-1234', $decoded['extra']['correlation_id']);
        $this->assertSame('order-1', $decoded['extra']['order_id']);
        $this->assertSame('payments', $decoded['extra']['provider']);
        $this->assertSame(2, $decoded['extra']['attempt']);
        $this->assertStringNotContainsString('lab-internal-token', (string) file_get_contents($path));
        unlink($path);

        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();

        $this->assertNull(Context::get('order_id'));
        $this->assertNull(Context::get('correlation_id'));
    }

    public function test_an_ordinary_user_cannot_read_the_observability_summary(): void
    {
        $user = User::factory()->create([
            'email' => 'demo@example.com',
        ]);

        $this->actingAs($user)->get('/observability')->assertForbidden();
        $this->actingAs($user)->getJson('/api/observability/summary')->assertForbidden();
    }

    public function test_readiness_stays_ready_when_only_the_provider_is_down(): void
    {
        Http::fake([
            'http://provider.test/health' => Http::response(['message' => 'The provider is unavailable.'], 503),
        ]);

        $this->getJson('/ready')
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.redis', 'ok')
            ->assertJsonPath('checks.provider_simulator', 'unavailable')
            ->assertJsonPath(
                'message',
                'The application can use its database and Redis. An unavailable provider does not change this result.',
            );
    }

    private function order(): Order
    {
        $user = User::factory()->create();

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

    private function attempt(Order $order, int $duration, string $operationId): void
    {
        IntegrationAttempt::query()->create([
            'provider' => 'simulator',
            'operation' => 'payments.charge',
            'order_id' => $order->id,
            'operation_id' => $operationId,
            'correlation_id' => $order->correlation_id,
            'duration_ms' => $duration,
            'outcome' => 'succeeded',
            'http_status' => 201,
        ]);
    }
}
