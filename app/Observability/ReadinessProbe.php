<?php

namespace App\Observability;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Reports whether the application can serve traffic.
 *
 * Database and Redis decide readiness. The provider simulator is reported beside
 * them and does not mark the application down when it is unavailable.
 */
final class ReadinessProbe
{
    /**
     * Check the local dependencies and the external provider.
     *
     * @return array{status: string, checks: array{database: string, redis: string, provider_simulator: string}, message: string}
     */
    public function report(): array
    {
        $database = $this->database();
        $redis = $this->redis();
        $simulator = $this->simulator();
        $ready = $database && $redis;

        return [
            'status' => $ready ? 'ready' : 'not_ready',
            'checks' => [
                'database' => $database ? 'ok' : 'unavailable',
                'redis' => $redis ? 'ok' : 'unavailable',
                'provider_simulator' => $simulator ? 'ok' : 'unavailable',
            ],
            'message' => $ready
                ? 'The application can use its database and Redis. An unavailable provider does not change this result.'
                : 'The application is not ready because the database or Redis is unavailable.',
        ];
    }

    /**
     * True when PostgreSQL accepts a trivial query.
     */
    private function database(): bool
    {
        try {
            DB::select('select 1 as ready');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * True when Redis answers a ping.
     */
    private function redis(): bool
    {
        try {
            Redis::connection()->ping();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * True when the simulator health route answers. A failure stays local to this check.
     */
    private function simulator(): bool
    {
        $url = config('resilience.simulator.url');
        $base = rtrim(is_string($url) ? $url : 'http://provider-simulator', '/');

        try {
            return Http::connectTimeout(1)->timeout(1)->get($base.'/health')->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
