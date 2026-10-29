# Replay an idempotency key

The same user, key, and payload must return the original order. A second order must not be created.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- Sign in as `demo@example.com` / `password`.
- Request a shipping quote and keep its `quote_id`.

## Action

Send the same JSON body twice with the same `Idempotency-Key`:

```bash
# Replace COOKIE and QUOTE_ID. The key must be 8 to 128 letters, numbers, dots, underscores, colons, or hyphens.
curl -s -D - http://127.0.0.1:8080/api/orders \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -H 'Idempotency-Key: demo-replay-key-01' \
  -H 'Cookie: COOKIE' \
  --data '{"quote_id":"QUOTE_ID","items":[{"product_id":1,"quantity":1}]}'
```

Repeat the command once.

## Expected evidence

- The first response is HTTP 202 with one `order_id`.
- The second response is HTTP 200 and the same `order_id`.
- The orders table has one row for that key.
- `tests/Feature/OrderFlowTest.php` asserts this replay.
- `tests/Unit/ProviderSimulatorTest.php` asserts that a repeated payment key stores one simulator charge, including two processes that charge the same key at the same time.

Overlapping HTTP requests are rejected by the unique index on user, scope, and key. PHPUnit does not start two parallel HTTP clients for that race.

## Cleanup

No simulator change is required. Leave the created order in place.
