<?php

namespace App\Observability;

use App\Integrations\ProviderResult;
use App\Models\IntegrationAttempt;
use Illuminate\Support\Facades\Log;

/**
 * Stores provider attempts and writes a structured log line without the payload.
 */
final class IntegrationAttemptRecorder
{
    /**
     * Persist one provider attempt.
     */
    public function record(
        ProviderResult $result,
        string $operation,
        ?string $orderId,
        ?string $operationId,
        ?string $correlationId,
    ): void {
        IntegrationAttempt::query()->create([
            'provider' => 'simulator',
            'operation' => $operation,
            'order_id' => $orderId,
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'duration_ms' => $result->durationMs,
            'outcome' => $result->outcome->value,
            'http_status' => $result->httpStatus,
        ]);

        Log::info('provider.call', [
            'provider' => 'simulator',
            'operation' => $operation,
            'order_id' => $orderId,
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'outcome' => $result->outcome->value,
            'http_status' => $result->httpStatus,
            'duration_ms' => $result->durationMs,
        ]);
    }
}
