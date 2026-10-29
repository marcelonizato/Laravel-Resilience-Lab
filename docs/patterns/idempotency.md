# Idempotency

## Problem

A client retry, a worker crash, or a lost HTTP response can submit the same order or the same charge more than once. A unique job id is not durable: the row disappears when the job finishes, and a second process can start before the first one commits.

## Decision

`POST /api/orders` requires an `Idempotency-Key` header of limited length. The key is unique per user and scope, together with a hash of the canonical payload. The same user, key, and payload replay the stored response and do not create another order. The same key with a different payload returns HTTP 409.

The insert is the concurrency control. A unique constraint rejects the second writer. Checking `exists()` first is not the guarantee.

The payment, shipment, and notification each receive their own key once. Every provider attempt and every reconciliation lookup reuses that key. The simulator stores one charge for a repeated payment key.

Outbox consumers record `outbox_consumptions` in the same transaction that claims the operation, so a republished event id does not call the provider again.

## Implementation

- `app/Domain/Orders/PlaceOrder.php`
- `app/Domain/Orders/IdempotentResponse.php`
- `app/Domain/Orders/CanonicalPayload.php`
- `app/Models/IdempotencyRequest.php`
- `app/Http/Requests/StoreOrderRequest.php`
- `services/provider-simulator/src/Ledger.php`

## Tests

- `tests/Feature/OrderFlowTest.php` (`test_the_same_idempotency_key_and_payload_replay_one_order`, `test_the_same_idempotency_key_with_a_different_payload_conflicts`, `test_confirmation_requires_an_idempotency_key_and_a_real_quote`)
- `tests/Unit/ProviderSimulatorTest.php` (`test_a_repeated_payment_key_stores_one_charge`, `test_two_processes_store_one_charge_for_the_same_key`)
- `tests/Feature/ReliableDeliveryTest.php` (`test_republishing_an_outbox_event_does_not_charge_again`)
- `tests/Feature/IntegrationProtectionTest.php` (`test_manual_redispatch_keeps_the_payment_identity`)

## Limitations

The HTTP replay test is sequential. Two overlapping HTTP requests are protected by the unique index, and that race is not driven by a parallel client in PHPUnit. Two processes do charge the simulator ledger with the same key at the same time, and that test stores one row. See `docs/decisions/idempotency.md`.
