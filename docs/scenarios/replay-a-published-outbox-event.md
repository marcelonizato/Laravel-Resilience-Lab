# Replay a published outbox event

If the publisher dispatches a job and crashes before marking the message published, the scheduler can dispatch that event id again. The second delivery must not create a second charge.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The automated test is the reliable way to force the crash window. A live crash depends on timing.

## Action

Run the focused test:

```bash
./vendor/bin/sail artisan test --compact --filter=test_republishing_an_outbox_event_does_not_charge_again
```

To inspect the mechanism, read `app/Outbox/OutboxConsumption.php`. The consumer writes the consumption row in the same transaction that claims the payment.

## Expected evidence

- The provider HTTP fake records no second charge.
- The payment remains a single row.
- The test name above is the evidence recorded for this scenario.

## Cleanup

None. The test uses the `testing` database and rolls its data back.
