# Testing failure scenarios

## Problem

A resilience claim that is only a comment, or a test that only stubs the database with SQLite, does not show that PostgreSQL locks, Redis coordination, or a real timeout behave as documented.

## Decision

PHPUnit is the only test runner. Unit tests cover backoff, transitions, and the simulator ledger with a controllable sleeper. Feature tests use PostgreSQL, including `FOR UPDATE SKIP LOCKED` on a second connection. Redis tests use a unique key prefix per test so leftover circuit state does not leak.

`Http::preventStrayRequests()` blocks accidental calls to real services. Provider behavior in most feature tests is `Http::fake()`. `SimulatorTimeoutTest` allows stray requests only for `http://provider-simulator` and skips when that host is down, so the suite still passes on a runner that has PostgreSQL and Redis but not the simulator.

Fast tests do not sleep for retry delays. Circuit tests pass a unix timestamp. The live timeout test bounds its lookup loop to a few seconds.

Test names and failure messages are English. The testing database is `testing`, not the demo database.

## Implementation

- `phpunit.xml` (`DB_DATABASE=testing`, `QUEUE_CONNECTION=sync`, stray HTTP blocked by `tests/TestCase.php`)
- `tests/Unit/`
- `tests/Feature/`
- `services/provider-simulator/` (exercised in process by `tests/Unit/ProviderSimulatorTest.php`)
- `.github/workflows/tests.yml` (PostgreSQL 18.6 and Redis 8.10.3 on the fast job; the simulator job runs the live timeout test)

## Tests

The scenario index is `docs/scenarios/README.md`. Representative classes:

- `tests/Feature/OrderFlowTest.php`
- `tests/Feature/ReliableDeliveryTest.php`
- `tests/Feature/OutboxConcurrencyTest.php`
- `tests/Feature/BulkheadIsolationTest.php`
- `tests/Feature/CircuitAndLimitsTest.php`
- `tests/Feature/SimulatorTimeoutTest.php`
- `tests/Unit/ProviderSimulatorTest.php`

## Limitations

The sync queue ignores delay, so coordination follow-ups stay pending in tests. Two OS-level workers competing for one payment were not started inside PHPUnit; lease recovery and `SKIP LOCKED` are the automated evidence. `BulkheadIsolationTest` does start two Redis workers: one holds a notification job while the other finishes a payment.
