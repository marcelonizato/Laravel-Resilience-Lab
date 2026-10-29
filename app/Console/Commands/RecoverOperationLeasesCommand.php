<?php

namespace App\Console\Commands;

use App\Domain\Payments\RecoverOperationLeases;
use Illuminate\Console\Command;

/**
 * Recovers operations left in processing by a stopped worker.
 */
class RecoverOperationLeasesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'operations:recover-leases';

    /**
     * @var string
     */
    protected $description = 'Recover processing operations whose leases have expired';

    /**
     * Recover one batch of expired leases.
     */
    public function handle(RecoverOperationLeases $recovery): int
    {
        $recovered = $recovery->recover();
        $this->components->info("Recovered {$recovered} operation(s).");

        return self::SUCCESS;
    }
}
