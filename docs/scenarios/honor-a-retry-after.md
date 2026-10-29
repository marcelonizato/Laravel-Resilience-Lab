# Honor a Retry-After response

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The payments worker is running.
- Sign in as `demo@example.com` / `password`.

## Action

1. Put the payment provider into rate-limited mode with a 45-second delay. The simulator stores no charge:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/payments \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"rate_limited","retry_after_seconds":45}'
```

2. Confirm an order.
3. Read the order timeline. It says the provider asked the application to wait. The stored delay is 45 seconds, which is inside the 1 to 120 second bound.
4. Return the provider to normal mode before the follow-up runs if you want that follow-up to succeed. Leaving rate-limited mode in place spends the attempt budget and moves the payment to review. It does not send a tight loop of requests.

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/payments \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"normal"}'
```

## Expected evidence

- The first response is HTTP 429 with `Retry-After: 45`.
- The ledger has no charge for that refused request.
- The next payment job is delayed by 45 seconds. The worker does not immediately send a burst of payment calls.
- HTTP 429 does not open the payment circuit.
- `tests/Feature/IntegrationProtectionTest.php` records the 45-second delay. The sync test driver runs the follow-up immediately, so the wall-clock wait is demonstrated by the Redis worker, not by PHPUnit.

## Cleanup

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```
