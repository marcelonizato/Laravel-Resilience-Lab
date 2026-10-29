# Check English copy and international demo data

The interface, validation, and demo catalog are English. Prices are USD cents. Times are UTC. No Brazilian postal code, tax id, or phone format is required.

## Prerequisites

- `bash scripts/setup.sh` has completed.

## Action

1. Open http://127.0.0.1:8080/login signed out. The document element is `<html lang="en">`.
2. Sign in as `demo@example.com` / `password`.
3. Open http://127.0.0.1:8080/orders. An empty account shows an English empty state. The seeded catalog is on the create screen, with `USD` prices.
4. Submit the create form with an empty city. Validation text is English.
5. Sign in as `demo@example.com` and open http://127.0.0.1:8080/lab. The response is HTTP 403 with an English forbidden page.
6. Sign in as `admin@example.com` / `password` and open the lab. Scenario names and descriptions are English.
7. Open an order timeline. Timestamps are labeled UTC.

## Expected evidence

- `APP_LOCALE` and `APP_FALLBACK_LOCALE` are `en`. `APP_FAKER_LOCALE` is `en_US`.
- `DemoCatalogTest` seeds USD products.
- `OrderFlowTest::test_active_products_are_listed_with_usd_prices` checks `USD` and a price display.
- `FailureLabTest::test_the_failure_lab_page_lists_scenarios_in_english` checks the lab copy.
- Guest and forbidden responses stay in English.

## Cleanup

Sign out. Do not change the locale files for this check.
