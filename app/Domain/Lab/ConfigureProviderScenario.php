<?php

namespace App\Domain\Lab;

use App\Integrations\Clients\SimulatorControl;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Applies one failure-lab scenario through the simulator control API.
 */
final class ConfigureProviderScenario
{
    /**
     * Create the scenario command.
     */
    public function __construct(private readonly SimulatorControl $control) {}

    /**
     * Apply a mode change or queue webhook deliveries.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function apply(string $provider, array $input): array
    {
        $scenario = $input['scenario'] ?? null;
        $definition = is_string($scenario) ? LabCatalog::find($scenario) : null;

        if ($definition === null) {
            throw new InvalidArgumentException('Choose a scenario from the failure lab catalog.');
        }

        if ($definition['kind'] === 'webhook') {
            if ($provider !== 'payments') {
                throw new InvalidArgumentException('Signed webhook scenarios are available for the payments provider.');
            }

            return $this->control->enqueue($this->deliveries($scenario, $input));
        }

        $delay = $input['delay_ms'] ?? $definition['delay_ms'];
        $retryAfter = $input['retry_after_seconds'] ?? $definition['retry_after_seconds'];
        $failCount = $input['fail_count'] ?? $definition['fail_count'];
        $malformedKind = $input['malformed_kind'] ?? $definition['malformed_kind'];

        return $this->control->configure($provider, [
            'mode' => $definition['mode'],
            'delay_ms' => is_int($delay) ? $delay : $definition['delay_ms'],
            'retry_after_seconds' => is_int($retryAfter) ? $retryAfter : $definition['retry_after_seconds'],
            'fail_count' => is_int($failCount) ? $failCount : $definition['fail_count'],
            'malformed_kind' => is_string($malformedKind) ? $malformedKind : $definition['malformed_kind'],
        ]);
    }

    /**
     * Clear simulated effects and return every provider to normal mode.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reset(): array
    {
        return $this->control->reset();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private function deliveries(string $scenario, array $input): array
    {
        $eventId = $input['event_id'] ?? null;
        $eventId = is_string($eventId) && $eventId !== '' ? $eventId : 'evt-'.Str::lower((string) Str::uuid());
        $type = $input['event_type'] ?? 'payment.succeeded';
        $type = $type === 'payment.failed' ? 'payment.failed' : 'payment.succeeded';
        $key = $input['idempotency_key'] ?? null;
        $reference = $input['provider_reference'] ?? null;
        $amount = $input['amount_cents'] ?? null;

        if (! is_string($key) || $key === '' || ! is_string($reference) || $reference === '' || ! is_int($amount)) {
            throw new InvalidArgumentException('A webhook scenario needs an idempotency key, a provider reference, and an amount in cents.');
        }

        $shared = [
            'idempotency_key' => $key,
            'provider_reference' => $reference,
            'amount_cents' => $amount,
            'currency' => 'USD',
        ];

        if ($scenario === 'out_of_order_webhook') {
            return [
                [
                    ...$shared,
                    'event_id' => $eventId,
                    'event_type' => 'payment.succeeded',
                    'version' => 2,
                    'delay_seconds' => 0,
                ],
                [
                    ...$shared,
                    'event_id' => $eventId.'-older',
                    'event_type' => 'payment.failed',
                    'version' => 1,
                    'delay_seconds' => 1,
                ],
            ];
        }

        return [
            [
                ...$shared,
                'event_id' => $eventId,
                'event_type' => $type,
                'version' => 1,
                'delay_seconds' => 0,
            ],
            [
                ...$shared,
                'event_id' => $eventId,
                'event_type' => $type,
                'version' => 1,
                'delay_seconds' => 1,
            ],
        ];
    }
}
