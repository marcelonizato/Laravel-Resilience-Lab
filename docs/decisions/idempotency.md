# Idempotency

## Problem

The caller's retry and the worker's retry are different keys. Reusing the HTTP key as the provider key would couple a changed order body to a charge. Generating a new provider key on every attempt would store a second charge after a timeout.

## Decision

The `Idempotency-Key` header identifies the HTTP request for one user. It is stored with a hash of the canonical JSON payload. A replay returns the original response. A different payload returns HTTP 409. Concurrent inserts collide on the unique index `idempotency_requests` uses for user, scope, and key. The loser of that race reads the committed row instead of creating a second order.

`PlaceOrder` creates the payment key once, inside the same transaction as the order. `ChargePayment`, reconciliation lookup, and manual redispatch all send that key. The shipment and notification keys are created once when those operations are inserted.

A unique queue job id is not treated as idempotency. The durable keys are the idempotency table, the outbox consumption row, and the provider key.

## Limitations

PHPUnit replays the HTTP request sequentially. The unique index is what makes the overlapping case safe, and that overlap is not driven by parallel clients in the suite. Two processes do call the simulator ledger with the same payment key at the same time. The lookup and insert share an immediate transaction, and the unique key leaves one charge.
