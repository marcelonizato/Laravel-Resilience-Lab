<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits authenticated API calls per user using the database cache.
 *
 * Redis is reserved for queues and outbound coordination. Keeping this limiter
 * on the database means a Redis outage does not block order creation. Webhook
 * receipt is not covered here; those routes keep signature verification instead.
 */
class LimitInboundRequests
{
    /**
     * Reject the request when the caller has exceeded the configured minute budget.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limit = config('resilience.inbound.per_minute');
        $maximum = is_numeric($limit) ? (int) $limit : 60;
        $user = $request->user();
        $key = 'inbound:'.($user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.$request->ip());
        $limiter = new RateLimiter(Cache::store('database'));

        if ($limiter->tooManyAttempts($key, $maximum)) {
            $retryAfter = $limiter->availableIn($key);

            return response()->json([
                'message' => 'Too many requests. Try again shortly.',
            ], 429)->header('Retry-After', (string) max(1, $retryAfter));
        }

        $limiter->hit($key, 60);

        return $next($request);
    }
}
