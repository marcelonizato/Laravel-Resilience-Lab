<?php

namespace App\Console\Commands;

use App\Webhooks\ScanWebhookInbox;
use Illuminate\Console\Command;

/**
 * Recovers webhook inbox rows that were not processed.
 */
class ScanWebhookInboxCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'webhooks:scan';

    /**
     * @var string
     */
    protected $description = 'Dispatch pending webhook inbox events';

    /**
     * Scan one batch of ready inbox events.
     */
    public function handle(ScanWebhookInbox $scanner): int
    {
        $dispatched = $scanner->scan();
        $this->components->info("Dispatched {$dispatched} webhook event(s).");

        return self::SUCCESS;
    }
}
