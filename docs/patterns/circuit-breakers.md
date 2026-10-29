# Circuit breakers

## Problem

When a provider is failing, every worker that keeps calling it adds latency and can exhaust connection pools. A declined payment or an HTTP 429 is not the same signal as an outage.

## Decision

Each provider operation has one Redis circuit with states `closed`, `open`, and `half_open`. Five consecutive outages open it for 30 seconds. One half-open probe holds a 15-second lease. A second caller waits. If the probe lease expires, another caller may probe.

Outages are connection failures, timeouts, and HTTP 408, 500, 502, 503, and 504. A closed-state success, a successful probe, HTTP 422, or a payment decline resets the failure count. HTTP 429 counts as a provider attempt and does not increment the failure count. A failed probe opens the circuit again.

An open circuit does not call the provider and does not mark the operation succeeded. The operation returns to pending with the same idempotency key, and `attempt_count` does not increase.

## Implementation

- `app/Support/Resilience/CircuitBreaker.php`
- `app/Support/Resilience/IntegrationGuard.php`
- `app/Support/Resilience/RedisScripts.php`
- `config/resilience.php` (`coordination.circuit`)

## Tests

- `tests/Feature/CircuitAndLimitsTest.php` (`test_five_outages_open_the_circuit_and_only_one_probe_is_admitted`, `test_a_decline_and_a_rate_limit_do_not_open_the_circuit`)
- `tests/Feature/IntegrationProtectionTest.php` (`test_an_open_circuit_does_not_call_the_provider_and_a_probe_can_recover`)
- `tests/Feature/ObservabilityTest.php` (`test_an_open_circuit_is_reported_from_redis`)

## Limitations

The open interval is per provider operation, not per order. Charge and lookup use separate circuits and share the payments rate limit. The decision record is `docs/decisions/circuit-breakers.md`.
