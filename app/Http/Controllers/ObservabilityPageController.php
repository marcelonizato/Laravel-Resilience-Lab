<?php

namespace App\Http\Controllers;

use App\Observability\ObservabilitySummary;
use App\Support\Administrator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders the observability dashboard from measured data.
 */
class ObservabilityPageController extends Controller
{
    /**
     * Show the first summary. The page polls the summary API after that.
     */
    public function index(ObservabilitySummary $summary): Response
    {
        abort_unless(Administrator::allows(request()->user()), 403);

        return Inertia::render('observability/Index', [
            'summary' => $summary->collect(),
        ]);
    }
}
