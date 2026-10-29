<?php

namespace App\Http\Controllers;

use App\Domain\Lab\ConfigureProviderScenario;
use App\Domain\Lab\LabCatalog;
use App\Http\Requests\UpdateLabScenarioRequest;
use App\Integrations\Clients\SimulatorControl;
use App\Integrations\SimulatorUnreachable;
use App\Support\Administrator;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * Administrator API for the failure lab.
 *
 * Responses never include the simulator's internal token.
 */
class LabController extends Controller
{
    /**
     * @var list<string>
     */
    private const PROVIDERS = ['payments', 'shipping', 'notifications'];

    /**
     * Show provider modes, the ledger counts, and the scenario catalog.
     */
    public function index(SimulatorControl $control): JsonResponse
    {
        $this->authorizeAdministrator();

        try {
            $snapshot = $control->snapshot();
            $reachable = true;
            $message = 'The simulator is reachable.';
        } catch (SimulatorUnreachable $exception) {
            $snapshot = null;
            $reachable = false;
            $message = $exception->getMessage();
        }

        return response()->json([
            'reachable' => $reachable,
            'message' => $message,
            'ledger' => $this->ledger($snapshot),
            'providers' => $this->providers($snapshot),
            'scenarios' => LabCatalog::list(),
        ]);
    }

    /**
     * Apply one scenario to one provider.
     */
    public function update(UpdateLabScenarioRequest $request, string $provider, ConfigureProviderScenario $scenarios): JsonResponse
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return response()->json([
                'message' => 'The provider was not found.',
            ], 404);
        }

        try {
            $result = $scenarios->apply($provider, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        } catch (SimulatorUnreachable $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 503);
        }

        return response()->json($result['body'], $result['status']);
    }

    /**
     * Reset the simulator ledger and return every provider to normal mode.
     */
    public function reset(ConfigureProviderScenario $scenarios): JsonResponse
    {
        $this->authorizeAdministrator();

        try {
            $result = $scenarios->reset();
        } catch (SimulatorUnreachable $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 503);
        }

        return response()->json($result['body'], $result['status']);
    }

    /**
     * Refuse the request when the caller is not the seeded administrator.
     */
    private function authorizeAdministrator(): void
    {
        abort_unless(Administrator::allows(request()->user()), 403);
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>|null
     */
    private function ledger(?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        $deliveries = $snapshot['webhook_deliveries'] ?? null;

        return [
            'charges' => $this->count($snapshot['charges'] ?? null),
            'shipments' => $this->count($snapshot['shipments'] ?? null),
            'notifications' => $this->count($snapshot['notifications'] ?? null),
            'quotes' => $this->count($snapshot['quotes'] ?? null),
            'webhook_deliveries' => [
                'pending' => is_array($deliveries) ? $this->count($deliveries['pending'] ?? null) : 0,
                'delivered' => is_array($deliveries) ? $this->count($deliveries['delivered'] ?? null) : 0,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return list<array<string, mixed>>
     */
    private function providers(?array $snapshot): array
    {
        if ($snapshot === null) {
            return [];
        }

        $providers = is_array($snapshot['providers'] ?? null) ? $snapshot['providers'] : [];
        $rows = [];

        foreach (self::PROVIDERS as $name) {
            $provider = is_array($providers[$name] ?? null) ? $providers[$name] : [];
            $rows[] = [
                'name' => $name,
                'mode' => is_string($provider['mode'] ?? null) ? $provider['mode'] : 'normal',
                'delay_ms' => $this->count($provider['delay_ms'] ?? null),
                'retry_after_seconds' => $this->count($provider['retry_after_seconds'] ?? null),
                'fail_remaining' => $this->count($provider['fail_remaining'] ?? null),
                'malformed_kind' => is_string($provider['malformed_kind'] ?? null) ? $provider['malformed_kind'] : 'invalid_json',
            ];
        }

        return $rows;
    }

    private function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
