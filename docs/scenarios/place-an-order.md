# Place an order

Phase 2 vertical slice. Reconciliation and webhooks are covered in `docs/scenarios/reconcile-a-lost-payment.md` and `docs/scenarios/accept-a-webhook.md`.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The provider simulator, Horizon workers, and scheduler containers are running.
- Sign in as `demo@example.com` / `password`.

## Action

1. Open http://127.0.0.1:8080/orders/create.
2. Set a quantity for one product.
3. Enter a city and a two-letter country code, then choose **Request shipping quote**.
4. Choose **Confirm order**.
5. Open the order. The progress text changes from payment pending to completed. The timeline shows payment succeeded, shipment created, and notification recorded. Times are labeled UTC and totals include the `USD` code.

To see an unknown payment, set the simulator payment provider to slow mode with a delay longer than the client timeout, confirm another order, and read **Payment confirmation pending** on the order screen. Return the provider to normal mode afterwards:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/payments \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"slow","delay_ms":5000}'
```

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```

## Expected evidence

- One order, one payment, one shipment, and one notification for the happy path.
- Repeating the same `Idempotency-Key` and payload does not create a second order.
- A payment timeout leaves the payment `unknown` and does not create a shipment. The simulator ledger can still contain the charge.

## Cleanup

Reset the simulator with the command above. Do not use `sail down -v`; that deletes database volumes.
