<?php

namespace App\Observability;

use App\Domain\Payments\PaymentState;
use App\Models\HttpObservation;
use App\Models\IntegrationAttempt;
use App\Models\OutboxMessage;
use App\Models\PaymentOperation;
use App\Models\WebhookEvent;
use App\Outbox\OutboxState;
use App\Support\Resilience\AgeDisplay;
use App\Support\Resilience\CircuitBreaker;
use App\Support\UtcTimestamp;
use App\Webhooks\WebhookState;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Builds the observability payload from stored attempts, queues, and circuit keys.
 *
 * Percentiles are omitted until the configured sample count exists in the window.
 * Order identifiers are not used as metric labels.
 */
final class ObservabilitySummary
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    private const CIRCUITS = [
        ['payments', 'charge'],
        ['payments', 'lookup'],
        ['shipping', 'quote'],
        ['shipping', 'create'],
        ['notifications', 'deliver'],
    ];

    /**
     * Create the summary from the live stores.
     */
    public function __construct(
        private readonly CircuitBreaker $circuits,
        private readonly QueueSnapshot $queues,
        private readonly AgeDisplay $ages,
    ) {}

    /**
     * Collect the current measurements.
     *
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $window = $this->windowSeconds();
        $minimum = $this->minimumSamples();
        $since = now()->subSeconds($window);

        return [
            'generated_at' => UtcTimestamp::iso(now()),
            'window_seconds' => $window,
            'minimum_samples' => $minimum,
            'http' => $this->http($since, $minimum),
            'provider_calls' => $this->providerCalls($since, $minimum),
            'circuits' => $this->circuitStates(),
            'queues' => $this->queues->capture(),
            'inbox' => $this->inbox(),
            'outbox' => $this->outbox(),
            'unknown_payments' => PaymentOperation::query()->where('state', PaymentState::Unknown)->count(),
        ];
    }

    /**
     * @return array{sample_count: int, error_count: int, latency_ms: array{p50: int|null, p95: int|null, sufficient_samples: bool}}
     */
    private function http(CarbonInterface $since, int $minimum): array
    {
        $query = HttpObservation::query()->where('created_at', '>=', $since);
        $samples = array_values((clone $query)->orderBy('duration_ms')->pluck('duration_ms')->map(fn (mixed $value): int => (int) $value)->all());
        $errors = (clone $query)->where('status_code', '>=', 400)->count();

        return [
            'sample_count' => count($samples),
            'error_count' => $errors,
            'latency_ms' => $this->latency($samples, $minimum),
        ];
    }

    /**
     * @return array{sample_count: int, error_count: int, retry_count: int, latency_ms: array{p50: int|null, p95: int|null, sufficient_samples: bool}}
     */
    private function providerCalls(CarbonInterface $since, int $minimum): array
    {
        $query = IntegrationAttempt::query()->where('created_at', '>=', $since);
        $samples = array_values((clone $query)->orderBy('duration_ms')->pluck('duration_ms')->map(fn (mixed $value): int => (int) $value)->all());
        $errors = (clone $query)->where('outcome', '!=', 'succeeded')->count();

        return [
            'sample_count' => count($samples),
            'error_count' => $errors,
            'retry_count' => $this->retries($since),
            'latency_ms' => $this->latency($samples, $minimum),
        ];
    }

    /**
     * Count attempts after the first for each operation inside the window.
     */
    private function retries(CarbonInterface $since): int
    {
        $groups = IntegrationAttempt::query()
            ->where('created_at', '>=', $since)
            ->whereNotNull('operation_id')
            ->selectRaw('operation_id, count(*) as attempts')
            ->groupBy('operation_id')
            ->get();

        $retries = 0;

        foreach ($groups as $group) {
            $attempts = (int) $group->getAttribute('attempts');
            $retries += max(0, $attempts - 1);
        }

        return $retries;
    }

    /**
     * @param  list<int>  $samples
     * @return array{p50: int|null, p95: int|null, sufficient_samples: bool}
     */
    private function latency(array $samples, int $minimum): array
    {
        $enough = count($samples) >= $minimum;

        return [
            'p50' => $enough ? $this->percentile($samples, 0.50) : null,
            'p95' => $enough ? $this->percentile($samples, 0.95) : null,
            'sufficient_samples' => $enough,
        ];
    }

    /**
     * Nearest-rank percentile. The samples are already sorted ascending.
     *
     * @param  list<int>  $samples
     */
    private function percentile(array $samples, float $rank): int
    {
        $index = (int) ceil($rank * count($samples)) - 1;
        $index = max(0, min(count($samples) - 1, $index));

        return $samples[$index];
    }

    /**
     * @return array{available: bool, message: string|null, items: list<array{provider: string, operation: string, state: string|null, failures: int|null}>}
     */
    private function circuitStates(): array
    {
        try {
            $items = [];

            foreach (self::CIRCUITS as [$provider, $operation]) {
                $items[] = [
                    'provider' => $provider,
                    'operation' => $operation,
                    'state' => $this->circuits->state($provider, $operation),
                    'failures' => $this->circuits->failures($provider, $operation),
                ];
            }

            return [
                'available' => true,
                'message' => null,
                'items' => $items,
            ];
        } catch (Throwable) {
            return [
                'available' => false,
                'message' => 'Circuit state could not be read from Redis.',
                'items' => array_map(fn (array $circuit): array => [
                    'provider' => $circuit[0],
                    'operation' => $circuit[1],
                    'state' => null,
                    'failures' => null,
                ], self::CIRCUITS),
            ];
        }
    }

    /**
     * @return array{pending: int, processing: int, oldest_age_seconds: int|null, oldest_age_display: string|null}
     */
    private function inbox(): array
    {
        $oldest = WebhookEvent::query()
            ->whereIn('state', [WebhookState::Pending, WebhookState::Processing])
            ->orderBy('received_at')
            ->value('received_at');

        return [
            'pending' => WebhookEvent::query()->where('state', WebhookState::Pending)->count(),
            'processing' => WebhookEvent::query()->where('state', WebhookState::Processing)->count(),
            ...$this->age($oldest),
        ];
    }

    /**
     * @return array{pending: int, publishing: int, oldest_age_seconds: int|null, oldest_age_display: string|null}
     */
    private function outbox(): array
    {
        $oldest = OutboxMessage::query()
            ->whereIn('state', [OutboxState::Pending, OutboxState::Publishing])
            ->orderBy('created_at')
            ->value('created_at');

        return [
            'pending' => OutboxMessage::query()->where('state', OutboxState::Pending)->count(),
            'publishing' => OutboxMessage::query()->where('state', OutboxState::Publishing)->count(),
            ...$this->age($oldest),
        ];
    }

    /**
     * @return array{oldest_age_seconds: int|null, oldest_age_display: string|null}
     */
    private function age(mixed $oldest): array
    {
        if (! $oldest instanceof CarbonInterface) {
            return [
                'oldest_age_seconds' => null,
                'oldest_age_display' => null,
            ];
        }

        $seconds = (int) $oldest->diffInSeconds(now(), absolute: true);

        return [
            'oldest_age_seconds' => $seconds,
            'oldest_age_display' => $this->ages->english($seconds),
        ];
    }

    private function windowSeconds(): int
    {
        $window = config('resilience.observability.window_seconds');

        return is_numeric($window) ? max(60, (int) $window) : 900;
    }

    private function minimumSamples(): int
    {
        $minimum = config('resilience.observability.minimum_samples');

        return is_numeric($minimum) ? max(1, (int) $minimum) : 5;
    }
}
