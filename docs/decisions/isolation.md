# Isolation, limits, and degraded quotes

## Problem

A slow notification backlog must not occupy the workers that charge payments. Calls per minute and simultaneous calls are different limits. A shipping quote can be unavailable without blocking the catalog, a saved draft, or a quote that is still valid.

## Decision

`WORKER_ROLE` starts one Horizon supervisor per container. Payments, shipping, notifications, and webhooks each have their own queue, and Compose limits those containers to 0.50 CPU and 512 MB. The web container does not run Horizon. PostgreSQL and Redis are shared, so a saturated database or Redis can still slow every role. This is not complete isolation.

Outbound calls per minute and simultaneous calls are separate Redis controls, keyed by provider. Shipping allows 10 calls per minute and 2 simultaneous calls. The semaphore stores an ownership token and a lease. Release removes only that token. An expired lease can be taken by the next caller, which covers a worker that died without releasing it. Neither control waits in a loop, and neither consumes the provider attempt budget.

Inbound API limits use the database cache, 60 requests per minute per user. A Redis outage therefore does not reject order creation before the order row is written. Webhook routes are not behind this limiter. Their control remains the signature check.

If Redis cannot answer an outbound coordination command, the job does not call the provider. It is rescheduled. That failure is reported and is not treated as a successful charge, shipment, or notification.

When a new shipping quote cannot be retrieved, the API returns the caller's unexpired USD quote for the same city and country, with `reused`, `age_display`, and `expires_at`. An expired quote is not presented as current. With no safe quote, the API returns 503, a draft can still be saved, and confirmation stays blocked.

## Tests

- `tests/Feature/BulkheadConfigurationTest.php`
- `tests/Feature/BulkheadIsolationTest.php`
- `tests/Feature/CircuitAndLimitsTest.php`
- `tests/Feature/IntegrationProtectionTest.php`

## Limitations

`BulkheadIsolationTest` runs two `queue:work` processes against separate Redis queues. One worker holds a notification job while the payment worker finishes, and the second notification stays queued. That test does not boot the Compose containers, so the CPU and memory limits are still checked from `compose.yaml`. Shared PostgreSQL and Redis remain contention points.
