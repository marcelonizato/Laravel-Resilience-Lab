# Reuse a shipping quote

## Prerequisites

- `bash scripts/setup.sh` has completed.
- Sign in as `demo@example.com` / `password`.
- Open http://127.0.0.1:8080/orders/create.

## Action

1. Request a shipping quote for a city and country. The quote shows an amount in USD and the time it remains valid.
2. Put shipping into unavailable mode:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/shipping \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"unavailable"}'
```

3. Request a quote for the same city and country again. The screen keeps the stored quote, says when it was received, and shows the time it remains valid.
4. Save a draft without confirming. The draft does not create a payment.
5. Request a quote for a different city. The application does not reuse the other destination. Confirmation stays blocked until a valid quote exists.
6. Return shipping to normal mode:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/shipping \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"normal"}'
```

## Expected evidence

- The reused response is HTTP 200 with `reused: true`, `age_display`, and `expires_at`.
- An expired quote is not returned as a current price.
- A draft can be saved when no quote is available, and no payment row is created.
- The catalog and order list do not call the shipping provider.

## Cleanup

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```
