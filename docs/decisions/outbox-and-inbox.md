# Outbox, inbox, and payment reconciliation

## Problem

The order, its payment identity, and the request to charge that payment must survive a crash or a Redis outage. Provider webhooks can arrive more than once and out of order. A timed-out charge may still exist in the provider ledger.

## Decision

Order placement writes the order, the payment row, and one outbox message in the same PostgreSQL transaction. The publisher claims pending messages with `FOR UPDATE SKIP LOCKED` and a 30-second lease, then dispatches the job. The message is marked published only after the queue accepts it. If Redis is down, the message stays pending and the scheduler publishes it later.

The consumer inserts `outbox_consumptions` in the same transaction that moves the operation to processing. A republished event keeps the same outbox id and does not call the provider again. Retries of a transient failure are new jobs without that outbox id, so they can still run. Published messages older than seven days are deleted. Pending and quarantined messages are kept.

`POST /api/webhooks/{provider}` checks an HMAC-SHA256 signature over the raw body and the delivery timestamp, then stores the event before returning `202`. The unique key is the provider plus the external event id. A duplicate that is already stored returns `200` and does not run the effect again. If the queue rejects the job, the row stays pending and `webhooks:scan` claims it. An older event version cannot change a payment that has already applied a newer version. Success and a definitive decline are terminal.

A payment timeout is stored as `unknown` with a reconciliation deadline. `payments:reconcile` looks up the original idempotency key and does not create a charge. A found charge is settled. A positive "not found" after the deadline becomes `needs_review`. A timeout during lookup leaves the payment unknown.

A worker that stops while a payment is processing leaves an expired lease. Recovery moves that payment to `unknown` instead of charging it again. Shipment and notification leases return to pending because those provider calls reuse a stable idempotency key.

Delivery is at least once. The project does not promise exactly-once delivery.

## Limitations

Shipping and notification webhook schemas are not accepted yet. Circuit breakers and outbound limits are described in `docs/decisions/circuit-breakers.md` and `docs/decisions/isolation.md`. A lookup timeout after the deadline does not become `needs_review`, because a transport failure is not evidence that the charge is missing.
