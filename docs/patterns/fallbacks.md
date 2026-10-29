# Fallbacks and graceful degradation

## Problem

A checkout that requires every provider to be healthy cannot save a draft, and a notification failure should not undo a payment that already succeeded. Showing a stale shipping price as if it were fresh would charge the wrong total.

## Decision

The product catalog and order lookup do not call external providers. When the shipping quote provider is unavailable, the application reuses the same user's unexpired USD quote for that city and country and reports its age and expiry. An expired quote is not reused. Without a safe quote the response is HTTP 503, a draft can still be saved, and confirmation stays blocked.

A payment timeout is labeled `Payment confirmation pending`. It does not create a shipment. A shipment that exhausts its budget is labeled `Delivery scheduling delayed`. A notification failure leaves payment and shipment state unchanged.

The application never invents a successful payment, shipment, or notification.

## Implementation

- `app/Domain/Shipping/RequestShippingQuote.php`
- `app/Domain/Shipping/ShippingQuoteDecision.php`
- `app/Domain/Orders/SaveDraftOrder.php`
- `app/Domain/Orders/OrderPresenter.php`
- `app/Domain/Notifications/DeliverOrderNotification.php`
- `app/Http/Controllers/ProductController.php`

## Tests

- `tests/Feature/IntegrationProtectionTest.php` (`test_an_unavailable_quote_reuses_an_unexpired_quote_and_blocks_a_new_destination`, `test_an_expired_quote_is_not_reused_and_a_draft_does_not_charge`)
- `tests/Feature/OrderFlowTest.php` (`test_a_draft_does_not_create_a_payment`, `test_a_notification_failure_keeps_the_payment_and_shipment`, `test_a_payment_timeout_is_unknown_and_does_not_create_a_shipment`)
- `tests/Feature/ObservabilityTest.php` (`test_readiness_stays_ready_when_only_the_provider_is_down`)
- `tests/Feature/DemoCatalogTest.php` (`test_demo_seed_creates_users_and_usd_products`)

## Limitations

Quote reuse is limited to the same user, city, country, and currency. There is no second shipping provider. Readiness stays ready when the simulator is down; liveness is `GET /up` and does not check dependencies.
