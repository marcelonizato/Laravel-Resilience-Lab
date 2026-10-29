<?php

namespace App\Integrations\Clients;

use App\Integrations\SimulatorUnreachable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Calls the simulator control routes with the internal token.
 *
 * The token is never returned, logged, or copied into an error message.
 */
final class SimulatorControl
{
    /**
     * Read the ledger snapshot.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return $this->json($this->request('get', '/control/ledger'));
    }

    /**
     * Set one provider mode.
     *
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public function configure(string $provider, array $body): array
    {
        return $this->result($this->request('put', '/control/providers/'.$provider, $body));
    }

    /**
     * Clear the ledger and return every provider to normal mode.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reset(): array
    {
        return $this->result($this->request('post', '/control/reset'));
    }

    /**
     * Queue webhook deliveries for the simulator worker.
     *
     * @param  list<array<string, mixed>>  $deliveries
     * @return array{status: int, body: array<string, mixed>}
     */
    public function enqueue(array $deliveries): array
    {
        return $this->result($this->request('post', '/control/webhooks', [
            'deliveries' => $deliveries,
        ]));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function request(string $method, string $path, array $body = []): Response
    {
        try {
            $pending = Http::baseUrl($this->baseUrl())
                ->withHeaders(['X-Internal-Token' => $this->token()])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(1)
                ->timeout(2);

            $response = match ($method) {
                'get' => $pending->get($path),
                'put' => $pending->put($path, $body),
                default => $pending->post($path, $body),
            };
        } catch (ConnectionException) {
            throw new SimulatorUnreachable('The provider simulator could not be reached.');
        }

        if ($response->status() === 401) {
            throw new SimulatorUnreachable('The provider simulator rejected the control request.');
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $result = $this->result($response);

        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new SimulatorUnreachable('The provider simulator could not be reached.');
        }

        return $result['body'];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function result(Response $response): array
    {
        $decoded = $response->json();
        $body = is_array($decoded) ? $decoded : [];
        $message = $body['message'] ?? null;

        if (is_string($message)) {
            $body['message'] = $this->withoutToken($message);
        }

        if ($body === []) {
            $body = [
                'message' => 'The provider simulator returned an unreadable response.',
            ];
        }

        return [
            'status' => $response->status(),
            'body' => $body,
        ];
    }

    /**
     * Remove the internal token if a response echoes it.
     */
    private function withoutToken(string $message): string
    {
        $token = $this->token();

        if ($token === '') {
            return $message;
        }

        return str_replace($token, '[redacted]', $message);
    }

    private function baseUrl(): string
    {
        $url = config('resilience.simulator.url');

        return rtrim(is_string($url) ? $url : 'http://provider-simulator', '/');
    }

    private function token(): string
    {
        $token = config('resilience.simulator.token');

        return is_string($token) ? $token : '';
    }
}
