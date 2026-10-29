<?php

namespace App\Http\Controllers;

use App\Observability\ReadinessProbe;
use Illuminate\Http\JsonResponse;

/**
 * Readiness route for local orchestration.
 *
 * Liveness stays on `/up` and does not call the provider. This route can fail
 * when PostgreSQL or Redis is down, and it stays ready when only the provider is down.
 */
class ReadinessController extends Controller
{
    /**
     * Report dependency checks.
     */
    public function show(ReadinessProbe $probe): JsonResponse
    {
        $report = $probe->report();

        return response()->json($report, $report['status'] === 'ready' ? 200 : 503);
    }
}
