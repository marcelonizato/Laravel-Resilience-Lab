# Compete for one operation

Two publishers must not lock the same outbox row, and a payment whose worker disappeared must not be charged again.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- PostgreSQL is the database under test. SQLite cannot prove `FOR UPDATE SKIP LOCKED`.

## Action

```bash
./vendor/bin/sail artisan test --compact --filter=test_skip_locked_lets_a_second_publisher_claim_another_message
./vendor/bin/sail artisan test --compact --filter=test_an_expired_payment_lease_becomes_unknown_without_another_charge
./vendor/bin/sail artisan test --compact --filter=test_the_semaphore_allows_one_holder_and_recovers_an_expired_lease
```

The first test holds a row lock on one connection and claims with `SKIP LOCKED` on a second connection. The lease test expires a processing lease and checks that recovery stores `unknown` without another charge. The semaphore test admits one holder and recovers an expired lease.

## Expected evidence

- The locked outbox id is absent from the second claim. The other pending id is present.
- An expired payment lease becomes `unknown`. Shipment and notification leases return to pending and keep their provider keys.
- A second semaphore acquire fails until the lease expires.

PHPUnit does not start two Horizon processes. The database lock and the Redis lease are the automated proof.

## Cleanup

None. These tests do not change the demo database.
