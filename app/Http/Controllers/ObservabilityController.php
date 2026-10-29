<?php

namespace App\Http\Controllers;

use App\Observability\ObservabilitySummary;
use App\Support\Administrator;
use Illuminate\Http\JsonResponse;

/**
 * Returns measured observability data for the seeded administrator.
 */
class ObservabilityController extends Controller
{
    /**
     * Summarize the current window, queues, circuits, inbox, and outbox.
     */
    public function show(ObservabilitySummary $summary): JsonResponse
    {
        abort_unless(Administrator::allows(request()->user()), 403);

        return response()->json($summary->collect());
    }
}
