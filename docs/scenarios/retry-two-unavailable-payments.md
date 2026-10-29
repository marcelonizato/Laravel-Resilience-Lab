# Retry two unavailable payments

Two HTTP 503 responses are transient. The third attempt can succeed. The payment identity does not change between attempts.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The payments worker is running (`WORKER_ROLE=payments`).
- Sign in as `demo@example.com` / `password`.

## Action

1. Open the failure lab as `admin@example.com` / `password` at http://127.0.0.1:8080/lab.
2. Set the payments provider to **Fail first** with a count of 2. The simulator returns 503 and stores nothing until that count is exhausted.
3. Sign in as the demo user and confirm one order.
4. Watch the order timeline. The payment succeeds after the failing calls, then one shipment is created.

The same sequence is asserted without the live simulator by `OrderFlowTest::test_two_unavailable_payments_then_succeed_within_the_attempt_budget`.

## Expected evidence

- Three payment calls, two of them HTTP 503.
- One payment row in `succeeded`, with `attempt_count` 3 and one provider reference.
- One shipment. The circuit stays closed because the threshold is five outages.

## Cleanup

On the failure lab, choose **Return to normal**, or:

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```
