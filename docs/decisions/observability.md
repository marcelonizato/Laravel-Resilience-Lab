# Observability and the failure lab

## Problem

Operators need to see whether a provider, a queue, or the application itself is failing. A dashboard that fills empty charts looks healthy when it is not. A control token in the browser would let any user change the simulator.

## Decision

The failure lab calls the simulator through `SimulatorControl`. The internal token stays in the server configuration and is stripped if a response echoes it. Only `admin@example.com` can open the lab, observability, and Horizon.

Logs use one JSON object per line. `OperationContext` adds `correlation_id`, `order_id`, `operation_id`, `event_id`, `provider`, and `attempt` when those values exist. The queue worker forgets scoped instances before the next job, which drops that context. HTTP requests accept `X-Correlation-Id` when it is a short safe token and return the same value.

Metrics come from `http_observations`, `integration_attempts`, Redis queue lists, circuit hashes, the inbox, and the outbox. Percentiles are omitted until the window has five samples. Order ids are stored on attempt rows and logs, not used as metric labels.

`GET /up` is liveness. `GET /ready` requires PostgreSQL and Redis. The provider simulator is reported beside them and cannot mark the application down by itself.

The simulator adds fail-first, malformed, and response-lost modes, and a webhook courier that signs deliveries with the same HMAC the application already checks.

## Consequences

PHPUnit uses the sync queue, so queue depth in tests is whatever is already in Redis, including zero. The dashboard does not invent a wait time when the ready list is empty. A notification backlog walkthrough still uses the reserved workers described in `docs/decisions/isolation.md`.
