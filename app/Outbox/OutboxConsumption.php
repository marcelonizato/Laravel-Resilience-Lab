<?php

namespace App\Outbox;

use Illuminate\Support\Facades\DB;

/**
 * Records that one outbox event was accepted by its consumer.
 *
 * The insert belongs in the same database transaction as the state change it
 * guards. A republished event keeps the same id and does not run again.
 */
final class OutboxConsumption
{
    /**
     * Claim the event for this transaction. Returns false when it was already consumed.
     */
    public function claim(string $outboxMessageId): bool
    {
        $inserted = DB::table('outbox_consumptions')->insertOrIgnore([
            'outbox_message_id' => $outboxMessageId,
            'consumed_at' => now(),
        ]);

        return $inserted === 1;
    }
}
