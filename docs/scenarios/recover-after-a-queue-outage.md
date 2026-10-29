# Recover after a queue outage

Sessions and the inbound rate limit use the database, so Redis can fail after the order or the webhook row is durable. Publication and the inbox scanner finish the work when Redis returns.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- You can stop and start only this project's Redis container:

```bash
./vendor/bin/sail stop redis
./vendor/bin/sail start redis
```

Do not stop unrelated Docker containers.

## Action

1. Stop Redis.
2. Confirm an order as `demo@example.com`. The HTTP request can fail when a later step needs Redis. The order and `outbox_messages` row should already exist if the database commit finished. Check with:

```bash
./vendor/bin/sail artisan tinker --execute="dump(App\Models\OutboxMessage::query()->orderByDesc('created_at')->limit(5)->get(['id', 'state'])->toArray());"
```

3. Start Redis again.
4. Wait for the scheduler, or publish immediately:

```bash
./vendor/bin/sail artisan outbox:publish
```

5. For a webhook, stop Redis and post one valid signed payment event using the steps in `docs/scenarios/accept-a-webhook.md`. The inbox row stays pending. Start Redis and run:

```bash
./vendor/bin/sail artisan webhooks:scan
```

## Expected evidence

- The order row and the outbox row survive the Redis outage.
- After publication, the payment worker charges once.
- A webhook stored during the outage is applied once by the scanner.
- `ReliableDeliveryTest::test_an_order_is_persisted_when_the_queue_is_unavailable`
- `ReliableDeliveryTest::test_a_webhook_is_stored_when_the_queue_is_unavailable_and_the_scanner_recovers_it`

## Cleanup

```bash
./vendor/bin/sail start redis
```

Confirm `./vendor/bin/sail ps` shows Redis running. Do not use `down -v`.
