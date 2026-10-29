# Queues

## Problem

Charging a provider inside the HTTP request makes checkout as slow and as fragile as the provider. `afterCommit` still loses the job when Redis is down after the database commits.

## Decision

`POST /api/orders` returns HTTP 202 and a tracking URL after the order and the outbox row commit. Work runs on four queues: `payments`, `shipping`, `notifications`, and `webhooks`. Each queue has a Horizon supervisor. `WORKER_ROLE` starts only that supervisor. The web container sets `WORKER_ROLE=web` and does not run Horizon.

Jobs carry identifiers and reload current state. They may run more than once. Business effects rely on leases, outbox consumption, and provider idempotency keys. Job `tries` stay at 1 because application code owns the retry. Job timeout is 15 seconds, below the 90-second Redis `retry_after`.

The scheduler publishes the outbox, scans the webhook inbox, reconciles unknown payments, and recovers expired leases.

## Implementation

- `app/Jobs/ProcessPayment.php`
- `app/Jobs/CreateShipmentJob.php`
- `app/Jobs/DeliverNotificationJob.php`
- `app/Jobs/ProcessWebhookEvent.php`
- `config/horizon.php`
- `routes/console.php`
- `compose.yaml` (`horizon-payments`, `horizon-shipping`, `horizon-notifications`, `horizon-webhooks`, `scheduler`)

## Tests

- `tests/Unit/OrderTransitionsTest.php` (`test_jobs_are_reserved_for_separate_queues`)
- `tests/Feature/BulkheadConfigurationTest.php`
- `tests/Feature/OrderFlowTest.php` (`test_a_confirmed_order_pays_ships_and_records_a_notification`)
- `tests/Feature/OutboxPublisherTest.php` (`test_a_queue_outage_leaves_the_message_pending`)

## Limitations

PHPUnit sets `QUEUE_CONNECTION=sync`, so the HTTP test runs the jobs in process. The Redis worker path is what Compose starts. It was not load-tested. `afterCommit` is not used as a substitute for the outbox.
