# Resilient webhooks

## Problem

A provider will retry a webhook when the receiver is slow or when the acknowledgement is lost. Processing the effect before the event is stored, or acknowledging a write that did not happen, drops or repeats the business change.

## Decision

`POST /api/webhooks/{provider}` has no session and no CSRF token. The signature is HMAC-SHA256 over the raw body and the delivery timestamp, compared with `hash_equals`. The timestamp must fall inside a configurable tolerance (300 seconds). Provider secrets are separate and are not logged. The body is limited to 65536 bytes, and the event type and schema are validated.

A valid event is stored before the response. The first delivery returns HTTP 202. A duplicate provider event id returns HTTP 200 and does not run the effect again. An invalid signature returns HTTP 401 and stores nothing. If Redis rejects the job, the inbox row stays pending and `webhooks:scan` claims it with a lease.

Processing is transactional. An older event version cannot change a payment that already applied a newer version. A succeeded or declined payment does not change state. The simulator signs each delivery with the current timestamp.

Only `payment.succeeded` and `payment.failed` are applied. Shipping and notification schemas return HTTP 422.

## Implementation

- `app/Http/Controllers/WebhookController.php`
- `app/Webhooks/ReceiveWebhook.php`
- `app/Webhooks/WebhookSignature.php`
- `app/Webhooks/ApplyWebhook.php`
- `app/Webhooks/ScanWebhookInbox.php`
- `services/provider-simulator/src/WebhookCourier.php`
- `services/provider-simulator/bin/deliver-webhooks.php`

## Tests

- `tests/Feature/ReliableDeliveryTest.php` (`test_five_duplicate_webhooks_have_one_effect`, `test_an_older_webhook_does_not_regress_success`, `test_an_invalid_signature_is_rejected_without_processing`, `test_a_webhook_is_stored_when_the_queue_is_unavailable_and_the_scanner_recovers_it`)
- `tests/Unit/ProviderSimulatorTest.php` (`test_duplicate_and_out_of_order_webhooks_are_queued_and_signed`)

## Limitations

The simulator queues payment webhooks only. Shipping and notification webhook effects are not implemented. The decision record is `docs/decisions/outbox-and-inbox.md`.
