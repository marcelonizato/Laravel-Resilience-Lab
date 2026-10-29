# Exhaust a retry budget

After the attempt budget, the operation stops calling the provider and shows a review state. A person can queue it again without minting a new provider key.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- Sign in as `demo@example.com` / `password` to see the order, and use a shell for redispatch.

## Action

1. Set payments to `unavailable`, confirm an order, and wait until the timeline says the payment needs review. The budget is three provider attempts.
2. Return the simulator to normal:

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```

3. Redispatch the reviewed payment. Replace the operation id:

```bash
./vendor/bin/sail artisan operations:redispatch payment OPERATION_ID
```

4. Open the order again.

The shipment form of this scenario is `docs/scenarios/time-out-a-shipment.md`. Its automated counterpart stops at `needs_review` after three timeouts.

## Expected evidence

- The payment is `needs_review` before redispatch, with `attempt_count` 3.
- After redispatch the same `idempotency_key` is used and the local attempt count starts over.
- `IntegrationProtectionTest::test_manual_redispatch_keeps_the_payment_identity` asserts the key.

## Cleanup

Reset the simulator with the command in step 2 if it is still unavailable.
