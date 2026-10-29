# Timeouts

## Problem

A provider that never answers will hold a worker until the process is killed. Treating that silence as a declined payment would hide a charge that the provider may already have stored.

## Decision

Each provider call uses a 1-second connection timeout and a 3-second total timeout. Both values come from `PROVIDER_CONNECT_TIMEOUT` and `PROVIDER_TIMEOUT`. A connection failure or a total timeout is classified as `unknown`, not as a business rejection.

Payment processing stores `unknown` and waits for reconciliation or a webhook. It does not send the same charge again. Shipment and notification timeouts are rescheduled with the same provider idempotency key until the attempt budget is spent.

Horizon job timeouts are 15 seconds. Redis `retry_after` is 90 seconds, so a job is not released back to the queue while it is still running. HTTP calls happen outside database transactions.

## Implementation

- `config/resilience.php` (`http.connect_timeout`, `http.timeout`)
- `app/Integrations/Clients/SimulatorHttp.php`
- `app/Domain/Payments/ChargePayment.php`
- `app/Domain/Shipping/CreateShipment.php`
- `config/horizon.php` (`timeout` => 15)
- `config/queue.php` (`retry_after` from `REDIS_QUEUE_RETRY_AFTER`, default 90)

## Tests

- `tests/Feature/OrderFlowTest.php` (`test_a_payment_timeout_is_unknown_and_does_not_create_a_shipment`, `test_a_shipment_timeout_keeps_the_paid_order_and_stops_after_the_budget`)
- `tests/Feature/SimulatorTimeoutTest.php` (real HTTP against the slow simulator; skipped when that host is unreachable)
- `tests/Unit/ProviderSimulatorTest.php` (slow mode waits before the ledger write)

## Limitations

`Http::fake()` proves classification. Only `SimulatorTimeoutTest` proves a real socket timeout, and it skips outside the Compose network. The sync queue used by PHPUnit runs the shipment retries immediately, so the wall-clock delay is visible on Redis workers, not in that test.
