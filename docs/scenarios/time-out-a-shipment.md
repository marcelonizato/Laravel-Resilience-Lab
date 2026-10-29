# Time out a shipment

The payment has already succeeded. A shipping timeout must not undo that payment, and the number of shipping calls must stay inside the attempt budget.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- Sign in as `demo@example.com` / `password`.
- Note an order id that is already paid, or confirm a new order while shipping is healthy and then switch modes before a second order. The automated test drives the timeout with a fake connection failure. This walkthrough uses the simulator's slow mode.

## Action

1. Confirm one order so you can see a completed payment. Leave that order alone.
2. Set shipping to slow mode, longer than the 3-second client timeout:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/shipping \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"slow","delay_ms":5000}'
```

3. Confirm a second order from http://127.0.0.1:8080/orders/create.
4. Open the new order. The payment can succeed. The shipment stays pending and then, after three attempts, shows **Delivery scheduling delayed**. The order page itself keeps responding.

## Expected evidence

- The paid order from step 1 is unchanged.
- The new order page returns HTTP 200.
- The shipment attempt count stops at 3. The progress label is `Delivery scheduling delayed`.
- `tests/Feature/OrderFlowTest.php` covers the same budget with a connection failure instead of a live delay.

## Cleanup

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```

Do not use `sail down -v`.
