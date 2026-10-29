# Circuit breakers and retries

## Problem

A provider that is timing out or returning server errors should not receive a new request from every worker. A quota response is a different signal from an outage. Retrying inside the HTTP client, and again in the queue, would multiply attempts.

## Decision

The queue is the only retry owner. Jobs set `tries` to 1. Transient provider failures are stored and dispatched again with `RetryDelay`.

`RetryDelay` uses exponential backoff plus at most 25 percent jitter. A `Retry-After` header replaces that delay when it is a whole number of seconds or an HTTP date. The delay is clamped to 1 through 120 seconds. An invalid header falls back to backoff. Workers do not sleep on the delay.

HTTP 429 is a provider attempt, so it counts toward the operation budget, but it does not increment the circuit failure count. The recorded timeline delay is the bounded `Retry-After` value. The sync test driver runs the follow-up immediately; Redis workers wait.

The circuit is one Redis hash per provider and operation, with states `closed`, `open`, and `half_open`. Five consecutive outages open it for 30 seconds. One half-open probe is admitted with a 15-second lease. A second caller waits. If the probe lease expires, another caller may probe. A successful probe, or any definitive provider response, closes the circuit and resets the failure count. A failed probe opens the circuit again.

Outages are connection failures, timeouts, and HTTP 408, 500, 502, 503, and 504. HTTP 422 and a payment decline are definitive responses, not outages. HTTP 429 releases a probe lease without changing the failure count.

An open circuit does not call the provider and does not invent success. The operation returns to pending with the same idempotency key. That deferral does not increment `attempt_count`. While PHPUnit uses the sync queue, a coordination deferral is left pending because the sync driver would ignore the delay and spin. The Horizon workers use Redis and honor the delay.

`operations:redispatch` queues a payment or shipment in `needs_review`, or a failed notification, again. The provider idempotency key is unchanged. The local attempt budget is reset because the previous budget was already spent.

## Tests

- `tests/Unit/RetryDelayTest.php`
- `tests/Feature/CircuitAndLimitsTest.php`
- `tests/Feature/IntegrationProtectionTest.php`

## Limitations

The sync queue cannot demonstrate the wall-clock wait. The open interval and probe lease are process-wide for that provider operation, not per order. A definitive decline resets the outage count even if earlier calls failed. Lookup and charge share the payments rate limit and semaphore, and they use separate circuits.
