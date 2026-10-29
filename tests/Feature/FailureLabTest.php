<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FailureLabTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_ordinary_user_cannot_open_the_failure_lab(): void
    {
        $user = User::factory()->create([
            'email' => 'demo@example.com',
        ]);

        $this->actingAs($user)->get('/lab')->assertForbidden();
        $this->actingAs($user)->getJson('/api/lab/providers')->assertForbidden();
    }

    public function test_the_administrator_can_read_modes_without_receiving_the_token(): void
    {
        Http::fake([
            'http://provider.test/control/ledger' => Http::response($this->snapshot('unavailable')),
        ]);

        $response = $this->actingAs($this->administrator())->getJson('/api/lab/providers');

        $response->assertOk();
        $response->assertJsonPath('reachable', true);
        $response->assertJsonPath('providers.0.mode', 'unavailable');
        $response->assertJsonPath('ledger.charges', 1);
        $this->assertStringNotContainsString('lab-internal-token', $response->getContent());

        Http::assertSent(function ($request): bool {
            return $request->hasHeader('X-Internal-Token', 'lab-internal-token')
                && str_ends_with($request->url(), '/control/ledger');
        });
    }

    public function test_the_administrator_can_set_a_scenario_and_reset_the_ledger(): void
    {
        Http::fake([
            'http://provider.test/control/providers/payments' => Http::response([
                'message' => 'The provider will answer 503 and store no side effect.',
                'mode' => 'unavailable',
            ]),
            'http://provider.test/control/reset' => Http::response([
                'message' => 'The simulator ledger was reset and every provider returned to normal mode.',
            ]),
            'http://provider.test/control/webhooks' => Http::response([
                'queued' => 2,
                'message' => 'Webhook deliveries were queued. The simulator worker signs and sends them.',
            ], 202),
        ]);

        $admin = $this->administrator();

        $this->actingAs($admin)->putJson('/api/lab/providers/payments/scenario', [
            'scenario' => 'unavailable',
        ])->assertOk()->assertJsonPath('mode', 'unavailable');

        $this->actingAs($admin)->putJson('/api/lab/providers/shipping/scenario', [
            'scenario' => 'duplicate_webhook',
            'idempotency_key' => 'payment-key',
            'provider_reference' => 'pay_demo',
            'amount_cents' => 1800,
        ])->assertUnprocessable()->assertJsonPath(
            'message',
            'Signed webhook scenarios are available for the payments provider.',
        );

        $this->actingAs($admin)->putJson('/api/lab/providers/payments/scenario', [
            'scenario' => 'duplicate_webhook',
            'idempotency_key' => 'payment-key',
            'provider_reference' => 'pay_demo',
            'amount_cents' => 1800,
        ])->assertStatus(202);

        $this->actingAs($admin)->postJson('/api/lab/reset')
            ->assertOk()
            ->assertJsonPath('message', 'The simulator ledger was reset and every provider returned to normal mode.');

        $this->assertStringNotContainsString('lab-internal-token', 'The simulator ledger was reset and every provider returned to normal mode.');
    }

    public function test_an_unreachable_simulator_does_not_invent_a_mode(): void
    {
        Http::fake(function (): never {
            throw new ConnectionException('The simulator connection failed.');
        });

        $response = $this->actingAs($this->administrator())->getJson('/api/lab/providers');

        $response->assertOk();
        $response->assertJsonPath('reachable', false);
        $response->assertJsonPath('providers', []);
        $response->assertJsonPath('message', 'The provider simulator could not be reached.');
        $this->assertStringNotContainsString('lab-internal-token', $response->getContent());
    }

    public function test_the_failure_lab_page_lists_scenarios_in_english(): void
    {
        $this->actingAs($this->administrator())
            ->get('/lab')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('lab/Index')
                ->where('scenarios.0.id', 'normal')
                ->where('scenarios.0.expected', 'The next call succeeds. A repeated idempotency key keeps the original row.'));
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'email' => 'admin@example.com',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(string $paymentMode): array
    {
        $provider = [
            'mode' => 'normal',
            'delay_ms' => 5000,
            'retry_after_seconds' => 30,
            'fail_remaining' => 0,
            'malformed_kind' => 'invalid_json',
        ];

        return [
            'charges' => 1,
            'shipments' => 0,
            'notifications' => 0,
            'quotes' => 0,
            'webhook_deliveries' => ['pending' => 0, 'delivered' => 0],
            'providers' => [
                'payments' => [...$provider, 'mode' => $paymentMode],
                'shipping' => $provider,
                'notifications' => $provider,
            ],
        ];
    }
}
