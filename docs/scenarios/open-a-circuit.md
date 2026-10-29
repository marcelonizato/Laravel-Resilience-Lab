# Open a circuit

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The provider simulator and the payments worker are running.
- Sign in as `demo@example.com` / `password`.

## Action

1. Put the payment provider into unavailable mode. This answers HTTP 503 and stores no charge:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/payments \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"unavailable"}'
```

2. Confirm two orders. Each payment is attempted until the circuit opens. The order timeline says that the circuit is open and that another attempt was scheduled without calling the provider.
3. Confirm one more order while the circuit is open. The simulator ledger does not gain a charge for that order.
4. Return the provider to normal mode and wait for the open interval, 30 seconds by default. One later attempt is the probe. After it succeeds, the circuit closes and another order can be charged.

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/payments \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"normal"}'
```

## Expected evidence

- No payment HTTP call is made while the circuit is open.
- The payment stays pending with the same idempotency key. It is not marked succeeded.
- After the open interval, one probe runs. A successful probe closes the circuit.
- `tests/Feature/CircuitAndLimitsTest.php` and `tests/Feature/IntegrationProtectionTest.php` cover the same rules without waiting 30 seconds.

## Cleanup

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```
