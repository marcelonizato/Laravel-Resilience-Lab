# Five-minute demonstration

Audience: a developer who wants to see one order survive a lost payment response. Use English UI labels as they appear on screen. Totals are USD. Times are UTC.

## 0:00 Setup

The stack is already running from `bash scripts/setup.sh`.

- Application: http://127.0.0.1:8080
- Demo user: `demo@example.com` / `password`
- Administrator: `admin@example.com` / `password`

Say clearly that these passwords and the simulator token are local demo values. No card data is collected.

## 0:30 Healthy order

1. Sign in as the demo user.
2. Open **Orders**, then create an order. Request a shipping quote for a city and a two-letter country code.
3. Confirm the order. Open it and wait until the timeline shows payment succeeded, shipment created, and notification recorded.
4. Point at the `USD` total and the UTC timestamps.

## 2:00 Lost payment response

1. Sign out and sign in as `admin@example.com`.
2. Open http://127.0.0.1:8080/lab.
3. Set payments to **Response lost**. Explain that the simulator stores the charge and then waits past the client timeout.
4. Sign back in as the demo user and confirm a second order.
5. Show **Payment confirmation pending**. Explain that this is not a decline and that no shipment exists yet.

## 3:30 One charge

1. As the administrator, open http://127.0.0.1:8080/observability.
2. Show queue depth, circuit state, and sample counts. If a percentile is blank, say that it stays blank until five samples exist.
3. Return payments to normal from the lab, or wait for reconciliation. The unknown payment becomes succeeded from the lookup or from a webhook, still with one simulator charge.
4. Reset the lab before the next demo.

## 4:30 What not to claim

- This Sail stack is not a production deployment.
- Workers are isolated from each other. PostgreSQL and Redis are shared.
- Delivery is at least once. The idempotency key and the inbox deduplicate effects.

## If something fails

Reset the simulator from the lab. Check `./vendor/bin/sail ps`. Do not run `sail down -v` during a demo; that deletes the database volume.
