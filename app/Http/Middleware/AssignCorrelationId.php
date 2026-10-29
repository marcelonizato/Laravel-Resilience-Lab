<?php

namespace App\Http\Middleware;

use App\Observability\OperationContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns a correlation id to the request and returns it on the response.
 */
class AssignCorrelationId
{
    /**
     * Create the middleware.
     */
    public function __construct(private readonly OperationContext $context) {}

    /**
     * Keep a caller-supplied correlation id when it is a short safe token.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->headers->get('X-Correlation-Id');
        $correlationId = is_string($incoming) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/', $incoming) === 1
            ? $incoming
            : (string) Str::uuid();

        $this->context->replace([
            'correlation_id' => $correlationId,
        ]);

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $correlationId);

        return $response;
    }
}
