<?php

namespace App\Console\Commands;

use App\Outbox\PublishOutboxMessages;
use Illuminate\Console\Command;

/**
 * Publishes pending transactional outbox messages.
 */
class PublishOutboxCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'outbox:publish';

    /**
     * @var string
     */
    protected $description = 'Publish pending outbox messages to their queues';

    /**
     * Publish one batch of ready outbox messages.
     */
    public function handle(PublishOutboxMessages $publisher): int
    {
        $published = $publisher->publish();
        $this->components->info("Published {$published} outbox message(s).");

        return self::SUCCESS;
    }
}
