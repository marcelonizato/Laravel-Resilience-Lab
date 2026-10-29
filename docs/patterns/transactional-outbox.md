# Transactional outbox

## Problem

Saving an order and then pushing a queue job are two operations. If Redis fails after the commit, the charge is never requested. If the process crashes after the push and before a published flag is stored, the event can be sent twice.

## Decision

The order, its items, the payment row, and one `orders.placed` outbox message are written in one PostgreSQL transaction. The publisher claims a batch with `FOR UPDATE SKIP LOCKED` and a short lease, dispatches outside that transaction, and marks the message published only after the queue accepts it. A Redis failure leaves the message pending for the scheduler.

A crash after publish and before the published mark can republish the same event id. The consumer inserts `outbox_consumptions` in the same transaction that moves the operation to processing, so the provider is not called again for that event id. A later retry of a transient failure omits that id and can still run.

Unsupported events are quarantined. Published messages older than seven days are deleted. Pending and quarantined messages are kept. Delivery is at least once. Exactly-once delivery is not promised.

HTTP calls are never made inside the database transaction.

## Implementation

- `app/Domain/Orders/PlaceOrder.php`
- `app/Outbox/PublishOutboxMessages.php`
- `app/Outbox/OutboxConsumption.php`
- `app/Console/Commands/PublishOutboxCommand.php`
- `app/Console/Commands/PruneOutboxCommand.php`

## Tests

- `tests/Feature/OutboxPublisherTest.php`
- `tests/Feature/OutboxConcurrencyTest.php` (`test_skip_locked_lets_a_second_publisher_claim_another_message`)
- `tests/Feature/ReliableDeliveryTest.php` (`test_republishing_an_outbox_event_does_not_charge_again`, `test_an_order_is_persisted_when_the_queue_is_unavailable`)

## Limitations

The second publisher in the concurrency test is another database connection in the same PHP process. It uses real PostgreSQL `SKIP LOCKED`. It is not two operating-system processes. See `docs/decisions/outbox-and-inbox.md`.
