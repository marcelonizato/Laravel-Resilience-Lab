# Accept a signed payment webhook

Phase 3. The application stores a validated webhook before it acknowledges the delivery. Repeating the same event id does not repeat the business effect.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The application is reachable at http://127.0.0.1:8080.
- An order exists whose payment is `unknown` or `pending`. Note its `idempotency_key` and `amount_cents` from the database.
- The demo signing secret is `payments-demo-secret` unless `WEBHOOK_SECRET_PAYMENTS` overrides it.

## Action

1. Build the JSON body. Keep the bytes you sign identical to the bytes you send.
2. Sign `"{unix timestamp}.{raw body}"` with HMAC-SHA256 and the payments secret.
3. Post the body five times with the same event id:

```bash
BODY='{"id":"evt_demo_1","type":"payment.succeeded","version":1,"data":{"idempotency_key":"PAYMENT_KEY","provider_reference":"pay_demo","amount_cents":1750,"currency":"USD"}}'
TS=$(date +%s)
SIG=$(printf '%s' "${TS}.${BODY}" | openssl dgst -sha256 -hmac 'payments-demo-secret' | awk '{print $2}')

for n in 1 2 3 4 5; do
  curl -s -o /tmp/webhook-response.txt -w '%{http_code}\n' \
    -X POST http://127.0.0.1:8080/api/webhooks/payments \
    -H 'Content-Type: application/json' \
    -H "X-Webhook-Timestamp: ${TS}" \
    -H "X-Webhook-Signature: ${SIG}" \
    --data-binary "${BODY}"
  cat /tmp/webhook-response.txt
  echo
done
```

4. To check ordering, send a `payment.succeeded` event with `"version": 2`, then a `payment.failed` event with a different id and `"version": 1`.

## Expected evidence

- The first delivery returns `202`. The next four return `200` and `"duplicate": true`.
- The payment succeeds once and one shipment is requested.
- The older failure does not change a payment that already succeeded.
- A wrong signature returns `401` and adds no inbox row.
- If Redis is stopped after the row is stored, `webhooks:scan` processes the pending row when Redis returns. Stopping Redis is optional and should be limited to this project's `redis` container.

## Cleanup

Restart this project's Redis container if it was stopped: `./vendor/bin/sail restart redis`. Do not use `down -v`.
