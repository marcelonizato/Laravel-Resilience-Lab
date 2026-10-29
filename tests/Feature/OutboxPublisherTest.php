<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Outbox\OutboxState;
use App\Outbox\PublishOutboxMessages;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class OutboxPublisherTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_queue_outage_leaves_the_message_pending(): void
    {
        $message = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '11111111-1111-4111-8111-111111111111'],
            'state' => OutboxState::Pending,
        ]);

        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Redis is unavailable.'));
        });

        $published = app(PublishOutboxMessages::class)->publish();

        $this->assertSame(0, $published);
        $this->assertDatabaseHas('outbox_messages', [
            'id' => $message->id,
            'state' => OutboxState::Pending->value,
        ]);
    }

    public function test_an_expired_publishing_lease_can_be_published_again(): void
    {
        $expired = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '22222222-2222-4222-8222-222222222222'],
            'state' => OutboxState::Publishing,
            'lease_expires_at' => now()->subMinute(),
            'attempts' => 1,
        ]);

        $held = OutboxMessage::query()->create([
            'type' => 'not.a.real.event',
            'version' => 1,
            'payload' => [],
            'state' => OutboxState::Publishing,
            'lease_expires_at' => now()->addMinute(),
            'attempts' => 1,
        ]);

        app(PublishOutboxMessages::class)->publish();

        $this->assertSame(OutboxState::Published, $expired->refresh()->state);
        $this->assertSame(OutboxState::Publishing, $held->refresh()->state);
    }

    public function test_an_unsupported_event_is_quarantined(): void
    {
        $message = OutboxMessage::query()->create([
            'type' => 'not.a.real.event',
            'version' => 1,
            'payload' => [],
            'state' => OutboxState::Pending,
        ]);

        app(PublishOutboxMessages::class)->publish();

        $this->assertSame(OutboxState::Quarantined, $message->refresh()->state);
    }

    public function test_published_messages_older_than_the_retention_window_are_deleted(): void
    {
        $old = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '55555555-5555-4555-8555-555555555555'],
            'state' => OutboxState::Published,
            'published_at' => now()->subDays(8),
        ]);
        $recent = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '66666666-6666-4666-8666-666666666666'],
            'state' => OutboxState::Published,
            'published_at' => now()->subDay(),
        ]);
        $pending = OutboxMessage::query()->create([
            'type' => 'orders.placed',
            'version' => 1,
            'payload' => ['payment_operation_id' => '77777777-7777-4777-8777-777777777777'],
            'state' => OutboxState::Pending,
            'published_at' => now()->subDays(9),
        ]);

        $this->artisan('outbox:prune')->assertSuccessful();

        $this->assertDatabaseMissing('outbox_messages', ['id' => $old->id]);
        $this->assertDatabaseHas('outbox_messages', ['id' => $recent->id]);
        $this->assertDatabaseHas('outbox_messages', ['id' => $pending->id]);
    }
}
