# Reject a changed idempotency payload

Reusing a key for a different order body is a conflict, not a new order.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- An order already exists for `Idempotency-Key: demo-replay-key-01` and a known payload. The previous guide creates that order.

## Action

Send the same key with a different quantity:

```bash
curl -s -D - http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -H 'Idempotency-Key: demo-replay-key-01' \
  -H 'Cookie: COOKIE' \
  --data '{"quote_id":"QUOTE_ID","items":[{"product_id":1,"quantity":2}]}'
```

## Expected evidence

- HTTP 409.
- The order count for that key stays at one.
- `OrderFlowTest::test_the_same_idempotency_key_with_a_different_payload_conflicts` asserts the same conflict.

## Cleanup

None. Do not delete the database volume.
