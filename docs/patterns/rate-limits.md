# Rate limits and concurrency control

## Problem

Calls per minute and simultaneous calls protect different resources. A local quota failure is not a provider outage, and two workers must not process the same operation at the same time. Busy-waiting would fill the worker with sleep.

## Decision

Inbound API routes allow 60 requests per minute per user and use the database cache, so a Redis outage does not block order creation or webhook receipt. Webhook routes are not behind that limiter.

Outbound limits live in Redis and are separate from the circuit breaker. Shipping allows 10 calls per minute and 2 simultaneous calls. Payments allow 60 per minute and 4 simultaneous calls. Notifications allow 30 per minute and 2 simultaneous calls.

The semaphore stores an ownership token and a lease. Release runs in `finally`. An expired lease can be taken by the next caller. A refused local limit or a busy semaphore returns the operation to pending without incrementing `attempt_count` and without calling the provider. If Redis cannot coordinate the call, the job does not call the provider.

Operation leases stop two workers from charging the same payment. The database constraint and the provider idempotency key remain the last safeguards.

## Implementation

- `app/Support/Resilience/OutboundRateLimit.php`
- `app/Support/Resilience/DistributedSemaphore.php`
- `app/Support/Resilience/OperationLease.php`
- `app/Http/Middleware/LimitInboundRequests.php`
- `config/resilience.php` (`coordination.limits`, `inbound.per_minute`)

## Tests

- `tests/Feature/CircuitAndLimitsTest.php` (`test_the_semaphore_allows_one_holder_and_recovers_an_expired_lease`, `test_calls_per_minute_are_independent_of_the_semaphore`)
- `tests/Feature/IntegrationProtectionTest.php` (`test_inbound_requests_are_limited_per_user`)
- `tests/Feature/ReliableDeliveryTest.php` (`test_an_expired_payment_lease_becomes_unknown_without_another_charge`)
- `tests/Feature/OutboxConcurrencyTest.php`

## Limitations

The sync test driver leaves coordination follow-ups pending because it would ignore the delay and spin. Redis workers honor the delay. PostgreSQL row locks are not a substitute for the Redis semaphore across processes.
