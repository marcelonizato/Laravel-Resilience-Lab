<?php

namespace App\Http\Middleware;

use App\Models\HttpObservation;
use App\Models\Order;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records one HTTP observation after the response has been prepared.
 *
 * A failed write does not change the response. Request bodies and secrets are not stored.
 */
class RecordHttpObservation
{
    /**
     * Pass the request through. Measurement happens in terminate.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Store the route name, status, and duration for a named application route.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($this->skip($request)) {
            return;
        }

        $name = $request->route()?->getName();

        if (! is_string($name) || $name === '' || str_starts_with($name, 'horizon')) {
            return;
        }

        $order = $request->route('order');

        if ($order instanceof Order) {
            Context::add('order_id', $order->id);
        }

        $start = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT');
        $duration = max(0, (int) round((microtime(true) - (float) $start) * 1000));
        $status = $response->getStatusCode();

        try {
            HttpObservation::query()->create([
                'route_name' => substr($name, 0, 120),
                'status_code' => $status,
                'duration_ms' => $duration,
            ]);

            Log::info('http.request', [
                'route' => $name,
                'status' => $status,
                'duration_ms' => $duration,
            ]);
        } catch (Throwable) {
            // The client already has a response. Metrics must not replace it.
        }
    }

    /**
     * Skip health, assets, and Horizon so those paths do not dominate the window.
     */
    private function skip(Request $request): bool
    {
        $path = $request->path();

        return $path === 'up'
            || str_starts_with($path, 'horizon')
            || str_starts_with($path, 'build')
            || str_starts_with($path, 'storage');
    }
}
