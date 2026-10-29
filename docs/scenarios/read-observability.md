# Read the observability dashboard

## Prerequisites

- The application is running at http://127.0.0.1:8080.
- Sign in as `admin@example.com` / `password`.
- At least one order has been placed if you want provider-call samples. With fewer than five samples in the 15-minute window, percentiles stay empty on purpose.

## Action

1. Open **Observability**.
2. Read the generated time, the window length, and the sample counts.
3. Compare HTTP errors, provider errors, retries, circuit state, queue depth, inbox age, outbox age, and unknown payments with the order timeline and Horizon.

`GET /ready` reports database and Redis. An unavailable provider is listed and does not make the application not ready. `GET /up` is liveness and does not call the provider.

## Expected evidence

- The page shows `Not enough samples for percentiles` until the window contains at least five HTTP samples or five provider calls.
- Unknown payments match rows whose state is `unknown`.
- Queue depth is a Redis list length. `No waiting job` means the ready list was empty when it was read.
- Logs are JSON lines and include `correlation_id` when the request or job had one. They do not include the simulator token or raw provider bodies.
- `demo@example.com` receives HTTP 403 for `/observability` and `/api/observability/summary`.

## Cleanup

No cleanup is required. Observations older than seven days are deleted by `http-observations:prune`. Provider attempts keep their own retention window.
