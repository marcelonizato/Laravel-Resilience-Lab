<?php

namespace App\Console\Commands;

use App\Models\OutboxMessage;
use App\Outbox\OutboxState;
use Illuminate\Console\Command;

/**
 * Deletes published outbox messages that are older than the retention window.
 *
 * Pending, publishing, and quarantined messages are kept.
 */
class PruneOutboxCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'outbox:prune';

    /**
     * @var string
     */
    protected $description = 'Delete published outbox messages older than the retention window';

    /**
     * Delete expired published messages. Consumption rows cascade with them.
     */
    public function handle(): int
    {
        $days = config('resilience.outbox.retention_days');
        $days = is_numeric($days) ? (int) $days : 7;
        $deleted = OutboxMessage::query()
            ->where('state', OutboxState::Published)
            ->where('published_at', '<', now()->subDays($days))
            ->delete();

        $this->components->info("Deleted {$deleted} published outbox message(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
