# Reconcile a lost payment response

Phase 3. A slow provider can commit a charge after the client has given up. Reconciliation reads that charge instead of creating another one.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The provider simulator, Horizon workers, and scheduler containers are running.
- Sign in as `demo@example.com` / `password`.

## Action

1. Put the payment provider into slow mode with a delay longer than the client timeout:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/payments \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"slow","delay_ms":5000}'
```

2. Confirm an order from http://127.0.0.1:8080/orders/create.
3. Open the order. The progress text is `Payment confirmation pending` and there is no shipment yet.
4. Wait until the simulator finishes the charge. The scheduler runs `payments:reconcile` every fifteen seconds. Refresh the order.
5. Return the simulator to normal mode:

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```

## Expected evidence

- The payment moves from `unknown` to `succeeded`.
- The timeline contains `Payment succeeded after reconciliation.`
- One shipment is created.
- The simulator ledger contains one charge for that payment key:

```bash
curl http://127.0.0.1:8090/control/ledger \
  -H 'X-Internal-Token: lab-internal-token'
```

## Cleanup

`control/reset` clears the simulator ledger and returns every provider to normal mode. It does not delete application orders.
