<?php

namespace App\Console\Commands;

use App\Models\IntegrationAttempt;
use Illuminate\Console\Command;

/**
 * Deletes provider attempt rows that are older than the retention window.
 */
class PruneIntegrationAttemptsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'integration-attempts:prune';

    /**
     * @var string
     */
    protected $description = 'Delete integration attempts older than the retention window';

    /**
     * Delete expired attempt rows.
     */
    public function handle(): int
    {
        $days = config('resilience.integration_attempts.retention_days');
        $days = is_numeric($days) ? (int) $days : 30;
        $deleted = IntegrationAttempt::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->components->info("Deleted {$deleted} integration attempt(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
