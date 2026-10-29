# Bulkheads and resource isolation

## Problem

One slow queue can occupy every worker. Separate queue names do not isolate work when a single process pool drains all of them.

## Decision

Compose runs a separate container for payments, shipping, notifications, and webhooks. Each container sets `WORKER_ROLE` so Horizon starts one supervisor. Payments, shipping, and notifications are limited to 0.50 CPU and 512 MB. The webhook worker uses the same memory limit. The simulator is limited to 0.50 CPU and 256 MB. Each supervisor allows two processes. Shipping outbound concurrency is also capped at two simultaneous calls.

A notification backlog stays on the notification container. Payment workers do not consume that queue. The web container does not run workers.

PostgreSQL and Redis are shared. This is not complete isolation.

## Implementation

- `compose.yaml`
- `config/horizon.php` (`environments` selected by `WORKER_ROLE`)
- `docs/decisions/isolation.md`
- `docs/scenarios/isolate-a-notification-backlog.md`

## Tests

- `tests/Feature/BulkheadConfigurationTest.php`
- `tests/Feature/BulkheadIsolationTest.php` (`test_a_slow_notification_queue_does_not_block_a_payment_worker`)

## Limitations

The isolation test starts two Redis workers in the test process. It does not start the Compose containers or apply their CPU and memory limits. Those limits stay in `BulkheadConfigurationTest` and in `docs/scenarios/isolate-a-notification-backlog.md`. PostgreSQL and Redis remain shared.
