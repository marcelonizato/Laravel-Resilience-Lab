<?php

namespace App\Console\Commands;

use App\Domain\Operations\RedispatchOperation;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Queues one exhausted operation again with its original provider identity.
 */
class RedispatchOperationCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'operations:redispatch {operation : payment, shipment, or notification} {id : Operation UUID}';

    /**
     * @var string
     */
    protected $description = 'Queue a reviewed payment, reviewed shipment, or failed notification again';

    /**
     * Redispatch the operation when its state allows another attempt.
     */
    public function handle(RedispatchOperation $redispatch): int
    {
        $operation = $this->argument('operation');
        $id = $this->argument('id');

        try {
            $redispatch->redispatch($operation, $id);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The operation was queued again with the same provider identity.');

        return self::SUCCESS;
    }
}
