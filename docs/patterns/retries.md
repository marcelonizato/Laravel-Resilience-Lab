# Retries

## Problem

Retrying a validation error or a declined payment wastes the attempt budget and can charge a customer twice. Retrying inside the HTTP client and again in the queue multiplies calls. Sleeping inside a worker holds a process that another order could use.

## Decision

The queue is the only retry owner. Jobs set `tries` to 1. Transient outcomes (connection failures, timeouts, and HTTP 408, 429, 500, 502, 503, and 504) are stored and dispatched again with `RetryDelay`.

Backoff is exponential with at most 25 percent jitter, clamped to 1 through 120 seconds. A `Retry-After` value that is a whole number of seconds or an HTTP date replaces that delay and is clamped to the same bounds. An invalid header falls back to backoff. Workers do not sleep on the delay.

HTTP 422 and a payment decline are terminal for that call. They are not retried. After three provider attempts, a payment or shipment moves to `needs_review`. A notification moves to `failed`. `operations:redispatch` queues the same operation again and resets the local attempt budget. The provider idempotency key stays the same.

Coordination refusals (open circuit, local rate limit, busy semaphore) reschedule work without incrementing `attempt_count`.

## Implementation

- `app/Support/Resilience/RetryDelay.php`
- `app/Support/Resilience/ExponentialBackoff.php`
- `app/Support/Resilience/FollowUpDispatch.php`
- `app/Domain/Operations/RedispatchOperation.php`
- `app/Console/Commands/RedispatchOperationCommand.php`
- `config/resilience.php` (`payments.attempt_budget`, `shipping.attempt_budget`, `notifications.attempt_budget`, `coordination.retry`)

## Tests

- `tests/Unit/RetryDelayTest.php`
- `tests/Unit/OrderTransitionsTest.php` (`test_backoff_grows_and_stays_bounded`, `test_exhausted_operations_can_be_queued_again`)
- `tests/Feature/OrderFlowTest.php` (`test_two_unavailable_payments_then_succeed_within_the_attempt_budget`)
- `tests/Feature/IntegrationProtectionTest.php` (`test_a_provider_retry_after_is_recorded_without_a_request_storm`, `test_manual_redispatch_keeps_the_payment_identity`)

## Limitations

PHPUnit uses the sync driver, which ignores `delay()`. Provider retries still run, so a test sees the final state without waiting. The 45-second `Retry-After` pause is stored on the timeline and honored by the Redis workers.
