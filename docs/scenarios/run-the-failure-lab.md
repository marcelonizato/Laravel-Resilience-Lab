# Run the failure lab

## Prerequisites

- `bash scripts/setup.sh` has been run, and the application is open at http://127.0.0.1:8080.
- Sign in as `admin@example.com` / `password`. The ordinary demo user receives HTTP 403 on this screen.
- The provider simulator is healthy at http://127.0.0.1:8090/health.

## Action

1. Open **Failure lab**.
2. Confirm the page shows the active mode for payments, shipping, and notifications, plus ledger counts. The internal token is not shown.
3. Select **Unavailable** for shipping and choose **Apply scenario**.
4. As `demo@example.com`, request a shipping quote for a city that has no unexpired quote. The quote API returns 503, a draft can still be saved, and confirmation stays blocked.
5. Return to the lab as the administrator and choose **Return to normal** for shipping, or **Reset ledger and return to normal**.

Webhook scenarios are payments only. **Duplicate webhook** and **Out-of-order webhook** need the payment idempotency key, provider reference, and amount in USD cents. The simulator queues the deliveries and its worker signs them.

## Expected evidence

- `GET /api/lab/providers` returns `reachable: true` and the selected mode.
- An unavailable shipping call stores no quote in the simulator ledger.
- After **Return to normal**, the payments, shipping, and notifications modes are `normal`.
- `PUT /api/lab/providers/shipping/scenario` with `duplicate_webhook` returns 422 and the message `Signed webhook scenarios are available for the payments provider.`

## Cleanup

Choose **Reset ledger and return to normal**, or:

```bash
curl -sS -X POST http://127.0.0.1:8090/control/reset \
  -H "X-Internal-Token: ${PROVIDER_SIMULATOR_TOKEN:-lab-internal-token}"
```

Reset removes simulated charges, shipments, notifications, quotes, and queued webhooks. It does not delete application orders.
