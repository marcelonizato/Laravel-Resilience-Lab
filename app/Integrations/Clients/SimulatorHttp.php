<?php

namespace App\Integrations\Clients;

use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;

/**
 * Shared HTTP caller for the provider simulator.
 *
 * Connection failures and total timeouts become an unknown outcome.
 * The caller decides whether that means "do not retry" or "reschedule".
 */
final class SimulatorHttp
{
    /**
     * Send a JSON POST and classify the response.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $requiredFields
     */
    public function post(string $path, array $payload, array $requiredFields = []): ProviderResult
    {
        $started = hrtime(true);

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->withHeaders($this->correlationHeaders())
                ->connectTimeout($this->connectTimeout())
                ->timeout($this->timeout())
                ->acceptJson()
                ->asJson()
                ->post($path, $payload);
        } catch (ConnectionException $exception) {
            return new ProviderResult(
                outcome: ProviderOutcome::Unknown,
                httpStatus: null,
                durationMs: $this->duration($started),
                providerReference: null,
                message: 'The provider did not answer before the timeout.',
            );
        }

        return $this->classify($response, $started, $requiredFields);
    }

    /**
     * Send a GET and classify the response.
     *
     * A 404 is a completed lookup that found no row. It is not a timeout.
     *
     * @param  list<string>  $requiredFields
     */
    public function get(string $path, array $requiredFields = []): ProviderResult
    {
        $started = hrtime(true);

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->withHeaders($this->correlationHeaders())
                ->connectTimeout($this->connectTimeout())
                ->timeout($this->timeout())
                ->acceptJson()
                ->get($path);
        } catch (ConnectionException $exception) {
            return new ProviderResult(
                outcome: ProviderOutcome::Unknown,
                httpStatus: null,
                durationMs: $this->duration($started),
                providerReference: null,
                message: 'The provider did not answer before the timeout.',
            );
        }

        return $this->classify($response, $started, $requiredFields);
    }

    /**
     * @param  list<string>  $requiredFields
     */
    private function classify(Response $response, int $started, array $requiredFields): ProviderResult
    {
        $duration = $this->duration($started);
        $status = $response->status();
        /** @var mixed $decoded */
        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];
        $reference = $body['provider_reference'] ?? null;
        $reference = is_string($reference) && $reference !== '' ? $reference : null;
        $retryAfter = trim($response->header('Retry-After'));
        $retryAfter = $retryAfter !== '' ? $retryAfter : null;

        if ($response->successful()) {
            foreach ($requiredFields as $field) {
                if (! array_key_exists($field, $body) || $body[$field] === null || $body[$field] === '') {
                    return new ProviderResult(
                        outcome: ProviderOutcome::Unknown,
                        httpStatus: $status,
                        durationMs: $duration,
                        providerReference: $reference,
                        message: 'The provider response was missing a required field.',
                        body: $body,
                        retryAfter: $retryAfter,
                    );
                }
            }

            return new ProviderResult(
                outcome: ProviderOutcome::Succeeded,
                httpStatus: $status,
                durationMs: $duration,
                providerReference: $reference,
                message: null,
                body: $body,
                retryAfter: $retryAfter,
            );
        }

        if (in_array($status, [408, 429, 500, 502, 503, 504], true)) {
            return new ProviderResult(
                outcome: ProviderOutcome::Transient,
                httpStatus: $status,
                durationMs: $duration,
                providerReference: null,
                message: 'The provider returned a transient error.',
                body: $body,
                retryAfter: $retryAfter,
            );
        }

        return new ProviderResult(
            outcome: ProviderOutcome::Failed,
            httpStatus: $status,
            durationMs: $duration,
            providerReference: null,
            message: 'The provider rejected the request.',
            body: $body,
            retryAfter: $retryAfter,
        );
    }

    private function baseUrl(): string
    {
        $url = config('resilience.simulator.url');

        return rtrim(is_string($url) ? $url : 'http://provider-simulator', '/');
    }

    private function connectTimeout(): float
    {
        $timeout = config('resilience.http.connect_timeout');

        return is_numeric($timeout) ? (float) $timeout : 1.0;
    }

    private function timeout(): float
    {
        $timeout = config('resilience.http.timeout');

        return is_numeric($timeout) ? (float) $timeout : 3.0;
    }

    private function duration(int $started): int
    {
        return max(0, (int) ((hrtime(true) - $started) / 1_000_000));
    }

    /**
     * Forward the current correlation id without logging the request body.
     *
     * @return array<string, string>
     */
    private function correlationHeaders(): array
    {
        $correlationId = Context::get('correlation_id');

        return is_string($correlationId) && $correlationId !== ''
            ? ['X-Correlation-Id' => $correlationId]
            : [];
    }
}
