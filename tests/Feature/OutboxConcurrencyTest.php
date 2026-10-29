<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Outbox\OutboxState;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutboxConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    public function test_skip_locked_lets_a_second_publisher_claim_another_message(): void
    {
        config([
            'database.connections.pgsql_peer' => config('database.connections.pgsql'),
        ]);
        DB::purge('pgsql_peer');

        $first = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '33333333-3333-4333-8333-333333333333'],
            'state' => OutboxState::Pending,
        ]);
        $second = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '44444444-4444-4444-8444-444444444444'],
            'state' => OutboxState::Pending,
        ]);

        DB::beginTransaction();

        try {
            OutboxMessage::query()->whereKey($first->id)->lockForUpdate()->first();

            $rows = DB::connection('pgsql_peer')->select(
                'select id from outbox_messages where state = ? for update skip locked',
                [OutboxState::Pending->value],
            );
            $ids = array_map(fn (object $row): string => (string) $row->id, $rows);

            $this->assertNotContains($first->id, $ids);
            $this->assertContains($second->id, $ids);
        } finally {
            DB::rollBack();
            OutboxMessage::query()->whereIn('id', [$first->id, $second->id])->delete();
        }
    }
}
