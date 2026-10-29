# Observability

## Problem

A dashboard of fixed numbers hides whether the system is actually failing. Logs without a correlation id cannot connect an HTTP request, a job, and a provider call. Treating a down provider as a dead application hides a dependency problem as an outage of the store itself.

## Decision

Logs are JSON lines. `X-Correlation-Id` is kept when it is a short safe token and is returned on the response. Jobs receive correlation from the outbox payload. The queue worker clears scoped context before the next job. Logs include `correlation_id`, `order_id`, `operation_id`, `event_id`, provider, and attempt when those values exist. Secrets, tokens, and full payment payloads are not logged. Order ids stay in logs, not in metric labels.

HTTP volume, errors, and latency come from `http_observations`. Provider volume, errors, retries, and latency come from `integration_attempts`. Percentiles stay null until the 15-minute window has five samples. Queue depth is the Redis list length. A missing Redis read is reported as unavailable rather than zero. Circuit state is read from the same Redis hashes the breakers use. The summary also reports oldest inbox and outbox age and the count of unknown payments.

`GET /up` is liveness. `GET /ready` requires PostgreSQL and Redis. An unavailable provider is listed and does not fail readiness.

## Implementation

- `app/Observability/JsonLogFormatter.php`
- `app/Observability/ObservabilitySummary.php`
- `app/Observability/OperationContext.php`
- `app/Observability/QueueSnapshot.php`
- `app/Observability/ReadinessProbe.php`
- `app/Http/Middleware/AssignCorrelationId.php`
- `app/Http/Middleware/RecordHttpObservation.php`
- `app/Http/Controllers/ObservabilityController.php`

## Tests

- `tests/Feature/ObservabilityTest.php`

## Limitations

OpenTelemetry and Prometheus are not installed. The sample window is 15 minutes. Fewer than five samples leave percentiles null on purpose. The decision record is `docs/decisions/observability.md`.
