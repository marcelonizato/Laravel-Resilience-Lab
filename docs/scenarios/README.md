# Acceptance scenarios

Each guide lists prerequisites, the action, the expected evidence, and cleanup. Automated coverage is named in the guide. Commands affect only this project's containers.

| Scenario | Guide | Automated evidence |
| --- | --- | --- |
| Happy path | [place-an-order.md](place-an-order.md) | `OrderFlowTest::test_a_confirmed_order_pays_ships_and_records_a_notification` |
| Shipping timeout | [time-out-a-shipment.md](time-out-a-shipment.md) | `OrderFlowTest::test_a_shipment_timeout_keeps_the_paid_order_and_stops_after_the_budget` |
| Two HTTP 503 responses | [retry-two-unavailable-payments.md](retry-two-unavailable-payments.md) | `OrderFlowTest::test_two_unavailable_payments_then_succeed_within_the_attempt_budget` |
| Same idempotency key | [replay-an-idempotency-key.md](replay-an-idempotency-key.md) | `OrderFlowTest::test_the_same_idempotency_key_and_payload_replay_one_order` |
| Same key, different payload | [reject-a-changed-idempotency-payload.md](reject-a-changed-idempotency-payload.md) | `OrderFlowTest::test_the_same_idempotency_key_with_a_different_payload_conflicts` |
| Charge committed, response lost | [reconcile-a-lost-payment.md](reconcile-a-lost-payment.md) | `SimulatorTimeoutTest` and `ReliableDeliveryTest::test_reconciliation_confirms_one_charge_after_a_lost_response` |
| Five duplicate webhooks | [accept-a-webhook.md](accept-a-webhook.md) | `ReliableDeliveryTest::test_five_duplicate_webhooks_have_one_effect` |
| Out-of-order webhook | [accept-a-webhook.md](accept-a-webhook.md) | `ReliableDeliveryTest::test_an_older_webhook_does_not_regress_success` |
| Invalid signature | [accept-a-webhook.md](accept-a-webhook.md) | `ReliableDeliveryTest::test_an_invalid_signature_is_rejected_without_processing` |
| Redis down during order creation | [recover-after-a-queue-outage.md](recover-after-a-queue-outage.md) | `ReliableDeliveryTest::test_an_order_is_persisted_when_the_queue_is_unavailable` |
| Redis down during webhook receipt | [recover-after-a-queue-outage.md](recover-after-a-queue-outage.md) | `ReliableDeliveryTest::test_a_webhook_is_stored_when_the_queue_is_unavailable_and_the_scanner_recovers_it` |
| Publisher crash after publish | [replay-a-published-outbox-event.md](replay-a-published-outbox-event.md) | `ReliableDeliveryTest::test_republishing_an_outbox_event_does_not_charge_again` |
| Open circuit | [open-a-circuit.md](open-a-circuit.md) | `IntegrationProtectionTest::test_an_open_circuit_does_not_call_the_provider_and_a_probe_can_recover` |
| HTTP 429 | [honor-a-retry-after.md](honor-a-retry-after.md) | `IntegrationProtectionTest::test_a_provider_retry_after_is_recorded_without_a_request_storm` |
| Two workers, one operation | [compete-for-one-operation.md](compete-for-one-operation.md) | `OutboxConcurrencyTest` and `ReliableDeliveryTest::test_an_expired_payment_lease_becomes_unknown_without_another_charge` |
| Slow notification backlog | [isolate-a-notification-backlog.md](isolate-a-notification-backlog.md) | `BulkheadIsolationTest::test_a_slow_notification_queue_does_not_block_a_payment_worker` |
| Quote unavailable | [reuse-a-shipping-quote.md](reuse-a-shipping-quote.md) | `IntegrationProtectionTest` quote tests |
| Worker restart during processing | [recover-an-expired-lease.md](recover-an-expired-lease.md) | `ReliableDeliveryTest::test_an_expired_payment_lease_becomes_unknown_without_another_charge` |
| Retry budget exhausted | [exhaust-a-retry-budget.md](exhaust-a-retry-budget.md) | `OrderFlowTest::test_a_shipment_timeout_keeps_the_paid_order_and_stops_after_the_budget` and `IntegrationProtectionTest::test_manual_redispatch_keeps_the_payment_identity` |
| English interface and USD demo data | [check-english-and-demo-data.md](check-english-and-demo-data.md) | `FailureLabTest::test_the_failure_lab_page_lists_scenarios_in_english` and `OrderFlowTest::test_active_products_are_listed_with_usd_prices` |
| Failure lab | [run-the-failure-lab.md](run-the-failure-lab.md) | `FailureLabTest` |
| Observability | [read-observability.md](read-observability.md) | `ObservabilityTest` |

Pattern write-ups are in `docs/patterns/`.
