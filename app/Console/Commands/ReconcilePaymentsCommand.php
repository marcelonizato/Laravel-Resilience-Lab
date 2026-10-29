<?php

namespace App\Console\Commands;

use App\Domain\Payments\ReconcilePayments;
use Illuminate\Console\Command;

/**
 * Settles unknown payments by reading the provider ledger.
 */
class ReconcilePaymentsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'payments:reconcile';

    /**
     * @var string
     */
    protected $description = 'Reconcile unknown payments with the provider';

    /**
     * Reconcile one batch of unknown payments.
     */
    public function handle(ReconcilePayments $reconcile): int
    {
        $changed = $reconcile->reconcile();
        $this->components->info("Reconciled {$changed} payment(s).");

        return self::SUCCESS;
    }
}
