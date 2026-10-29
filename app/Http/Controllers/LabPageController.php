<?php

namespace App\Http\Controllers;

use App\Domain\Lab\LabCatalog;
use App\Support\Administrator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders the failure lab for the seeded administrator.
 */
class LabPageController extends Controller
{
    /**
     * Show the scenario catalog. Live provider state is loaded from the lab API.
     */
    public function index(): Response
    {
        abort_unless(Administrator::allows(request()->user()), 403);

        return Inertia::render('lab/Index', [
            'scenarios' => LabCatalog::list(),
        ]);
    }
}
