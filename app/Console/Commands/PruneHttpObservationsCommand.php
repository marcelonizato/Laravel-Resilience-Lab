<?php

namespace App\Console\Commands;

use App\Models\HttpObservation;
use Illuminate\Console\Command;

/**
 * Deletes HTTP observations that are older than the retention window.
 */
class PruneHttpObservationsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'http-observations:prune';

    /**
     * @var string
     */
    protected $description = 'Delete HTTP observations older than the retention window';

    /**
     * Delete expired observation rows.
     */
    public function handle(): int
    {
        $days = config('resilience.observability.http_retention_days');
        $days = is_numeric($days) ? (int) $days : 7;
        $deleted = HttpObservation::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info('Deleted '.$deleted.' HTTP observations older than '.$days.' days.');

        return self::SUCCESS;
    }
}
