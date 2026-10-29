# Implementation status

This file records actual progress for the Laravel Resilience Lab. A phase is complete only when its acceptance checks have been executed and the results are recorded here.

## Current state

- Phase 1 (environment and foundation) is complete.
- Phase 2 (working vertical slice) is complete.
- Phase 3 (reliable delivery and recovery) is complete.
- Phase 4 (integration protection) is complete.
- Phase 5 (failure lab and observability) is complete.
- Phase 6 (portfolio and final review) is complete, with the limitations recorded in the Phase 6 section.
- A follow-up on 2026-10-28 closed two acceptance gaps that Phase 6 had left as documentation: a live notification backlog against a separate payment worker, and one simulator charge when two processes use the same payment key.
- The application was bootstrapped from the official Vue starter kit commit `60a679e4844166b745c1800d86c11fe95a0059e2` (2026-10-28). Starter-kit feature selection kept the kit defaults: registration, email verification, two-factor authentication, passkeys, and password confirmation.
- `CURSOR_PROJECT_INSTRUCTIONS.md` is still present.

## Chosen stack

| Component | Resolved version |
| --- | --- |
| Laravel | 13.39.0 |
| PHP | 8.4.27, Sail runtime `sail-8.4/app` built from `ubuntu:24.04` |
| Node in the Sail image | 24.22.1 |
| Laravel Sail | 1.69.0 |
| PostgreSQL | `postgres:18.6-alpine` |
| Redis | `redis:8.10.3-alpine` |
| Laravel Horizon | 5.50.1 |
| Provider simulator | FrankenPHP `dunglas/frankenphp:1.13.4-php8.4-alpine`, image `laravel-resilience-lab/provider-simulator:1` |
| Inertia Laravel | 3.5.2 |
| Vue / Inertia Vue | 3.5.44 / 3.9.1 |
| Tests | PHPUnit 12.5.42 |
| Larastan | 3.13.2 |
| Pint | 1.32.1 |

The official starter kit ships PHPUnit, so the project uses PHPUnit. Pest was not installed.

The Composer bootstrap image publishes only a `latest` tag. `scripts/setup.sh` pins `laravelsail/php84-composer@sha256:a2716e93e577c80bca7551126056446c1e06cb141af652ee6932537158108400`. Runtime service images in `compose.yaml` use explicit tags, not `latest`.

## Phase 1 decisions

- Locale, fallback locale, and Faker locale are `en` / `en_US`. The document language follows the application locale, and the served homepage is `<html lang="en">`.
- Sessions stay on the database. Queues and cache use Redis. The web container runs `artisan serve` only. Horizon is installed and is not started in this phase.
- Horizon authorization does not allow every local user. Only `admin@example.com` can open `/horizon`. The ordinary demo user receives HTTP 403.
- Catalog prices are integer USD cents. The product migration adds PostgreSQL checks for a non-negative price and a three-letter currency code. Laravel 13's schema builder has no `Blueprint::check()` method, so those checks are raw SQL statements.
- Demo seeders are idempotent. A second seed leaves 4 products and 2 users.
- A project license was not selected. No `LICENSE` file was added.

## Phase 1 checks

Commands were run from the project directory on 2026-10-28.

| Check | Command | Result |
| --- | --- | --- |
| Containers start | `bash scripts/setup.sh` | Pass. `laravel-resilience-lab` PostgreSQL and Redis became healthy, then the application container started. |
| Repeatable setup | `bash scripts/setup.sh` a second time | Pass. Existing `.env` and application key were preserved. Output: `Nothing to migrate.` Seed completed. Product count stayed 4 and user count stayed 2. |
| Migrations and seed | `./vendor/bin/sail artisan migrate --no-interaction --force --seed` | Pass. Users, cache, jobs, passkeys, two-factor columns, and products migrated. Demo users and USD products seeded. |
| Frontend build | `./vendor/bin/sail npm run build` | Pass. Vite build completed and `public/build/manifest.json` exists. |
| Baseline tests | `./vendor/bin/sail artisan test` | Pass. 43 tests, 143 assertions, about 3.2 seconds. |
| Formatting | `./vendor/bin/sail composer exec pint -- --test` | Pass. |
| Homepage | `curl -D - http://127.0.0.1:8080` | Pass. HTTP 200, `PHP/8.4.27`, `<html lang="en">`, application name Resilient Orders. |
| Login | Browser, `demo@example.com` / `password` | Pass. Reached `http://127.0.0.1:8080/dashboard` with the English title `Dashboard - Resilient Orders`. |
| Horizon denial | Browser, same demo user, `/horizon` | Pass. Title `Forbidden`, heading `403`. |
| Idempotent seed | `./vendor/bin/sail artisan db:seed --force` | Pass. Counts stayed at 4 products and 2 users. |

`npm ci` succeeded on the second setup using `package-lock.json`.

## Phase 2 decisions

- Confirmation requires a stored shipping quote that belongs to the user, is unexpired, and is priced in USD. A draft can be saved without a quote and does not create a payment.
- The caller's `Idempotency-Key` identifies the HTTP request. The payment, shipment, and notification each get a separate key that is reused for every provider attempt.
- The order, its items, the payment row, and the `orders.placed` outbox message are written in one PostgreSQL transaction. HTTP calls happen after that transaction commits.
- A payment timeout or connection failure is stored as `unknown` and is not retried. The reconciliation deadline is recorded for a later phase. Transient `5xx` responses are rescheduled until three attempts, then `needs_review`.
- A shipment or notification timeout is rescheduled. A notification failure does not change payment or shipment state.
- The simulator's slow mode waits before committing the side effect and continues after the client disconnects, so a timed-out payment can still exist in the simulator ledger.
- Horizon supervisors are selected with `WORKER_ROLE`. The web container is `web` and does not run workers. Payments, shipping, and notifications each have a container limited to 0.50 CPU and 512 MB. The simulator is limited to 0.50 CPU and 256 MB. `docker inspect` showed `NanoCpus=500000000` for both a payment worker and the simulator.
- Queue tests in PHPUnit use the sync driver. One feature test calls the running simulator over HTTP. The live demo path uses Redis.

## Phase 2 checks

Commands were run from the project directory on 2026-10-28.

| Check | Command | Result |
| --- | --- | --- |
| Formatting | `./vendor/bin/sail composer exec pint -- --test` | Pass. |
| Static analysis | `./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress` | Pass. 0 errors. |
| Frontend build | `./vendor/bin/sail npm run build` | Pass. |
| Typecheck | `./vendor/bin/sail npm run types:check` | Pass. |
| Test suite | `./vendor/bin/sail artisan test --compact` | Pass. 69 tests, 268 assertions, about 5.8 seconds. Includes the live simulator timeout. |
| Containers | `./vendor/bin/sail up -d --build --wait` | Pass. Simulator, three Horizon roles, and the scheduler became healthy. |
| Migration | `./vendor/bin/sail artisan migrate --no-interaction --force` | Pass. Order processing tables created. |
| Live order | Session request as `demo@example.com` | Pass. Quote `USD 7.50`, order `202`, then payment succeeded, shipment created, and notification recorded. Total `USD 32.49`. Timeline times are UTC. |
| Unknown payment | `SimulatorTimeoutTest` against `http://provider-simulator` | Pass. Client timeout stored `unknown`. Lookup by the payment key returned one `succeeded` simulator charge. |

## Phase 3 decisions

- The publisher still claims rows with `FOR UPDATE SKIP LOCKED`. A second database connection cannot lock a row the first connection already holds.
- Consumers write `outbox_consumptions` in the same transaction that moves an operation to processing. A republished outbox id does not call the provider again. A later retry job omits that id, so a transient failure can still be retried.
- Published outbox messages older than seven days are deleted. Pending and quarantined messages are kept.
- `POST /api/webhooks/{provider}` has no session and no CSRF token. The signature is HMAC-SHA256 over the raw body and the delivery timestamp, compared with `hash_equals`. A duplicate provider event id returns `200` and does not run the effect again. Invalid signatures return `401` and store nothing.
- If Redis rejects the webhook job, the inbox row stays pending. `webhooks:scan` claims it with a lease and dispatches it again.
- An older event version cannot change a payment that already applied a newer version. A succeeded or declined payment does not change state.
- Unknown payments are looked up by the original idempotency key. A found charge is settled. A `404` after the deadline becomes `needs_review`. A timeout during lookup leaves the payment unknown, because a transport failure is not evidence that the charge is missing.
- An expired payment processing lease becomes `unknown` and is not charged again. Expired shipment and notification leases return to pending and reuse the same provider key.
- The `horizon-webhooks` service uses `WORKER_ROLE=webhooks`. The scheduler runs inbox recovery, reconciliation, and lease recovery.

## Phase 3 checks

Commands were run from the project directory on 2026-10-28.

| Check | Command | Result |
| --- | --- | --- |
| Formatting | `./vendor/bin/sail composer exec pint` on the phase 3 paths | Pass. Pint fixed import order and then reported those files formatted. |
| Static analysis | `./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress` | Pass. 0 errors. |
| Test suite | `./vendor/bin/sail artisan test --compact` | Pass. 81 tests, 360 assertions, about 6.9 seconds. |
| Lost response | `tests/Feature/SimulatorTimeoutTest.php` | Pass. 12 assertions, about 2.1 seconds. One simulator charge, then reconciliation created one shipment. The ledger reported one charge. |
| Duplicate webhooks | `ReliableDeliveryTest` | Pass. Five deliveries of one event id produced one success and one shipment. |
| Out-of-order webhook | `ReliableDeliveryTest` | Pass. A version 1 failure did not regress a version 2 success. |
| Invalid signature | `ReliableDeliveryTest` | Pass. HTTP 401 and no inbox row. |
| Queue outage | `ReliableDeliveryTest` | Pass. Order and webhook rows stayed durable, then publication and the inbox scanner recovered them. |
| Webhook worker | `./vendor/bin/sail up -d horizon-webhooks` and `./vendor/bin/sail restart scheduler` | Pass. `horizon-webhooks` and the scheduler were running after the commands. The dev migration `2026_10_28_180000_add_webhook_inbox_and_operation_leases` was applied. |

## Phase 4 decisions

- The queue is the only retry owner. Jobs keep `tries` at 1. `RetryDelay` adds at most 25 percent jitter to the exponential delay and replaces that delay when `Retry-After` is a whole number of seconds or an HTTP date. The delay is clamped to 1 through 120 seconds. Workers do not sleep on it.
- HTTP 429 counts as a provider attempt and does not increment the circuit failure count. Connection failures, timeouts, and HTTP 408, 500, 502, 503, and 504 are outages. HTTP 422 and a payment decline reset the outage count because the provider answered.
- Each provider operation has one Redis circuit: `closed`, `open`, and `half_open`. Five consecutive outages open it for 30 seconds. One half-open probe holds a 15-second lease. An open circuit does not call the provider and does not mark the operation succeeded.
- Calls per minute and simultaneous calls are separate Redis limits. Shipping allows 10 calls per minute and 2 simultaneous calls. A refused local limit or an open circuit returns the operation to pending without incrementing `attempt_count`. The sync test driver leaves that follow-up pending because it ignores queue delay. Redis workers honor the delay.
- Inbound API limits use the database cache, 60 requests per minute per user. Webhook routes are not behind that limiter. If Redis cannot coordinate an outbound call, the job does not call the provider.
- An unavailable quote returns the same user's unexpired USD quote for that city and country, with its age and expiry. An expired quote is not reused. Without a safe quote, the response is 503, a draft can still be saved, and confirmation stays blocked.
- `operations:redispatch` queues a reviewed payment, a reviewed shipment, or a failed notification again. The provider idempotency key stays the same and the local attempt budget is reset.
- The simulator accepts `normal`, `slow`, `unavailable`, and `rate_limited`. Unavailable stores nothing and returns 503. Rate-limited stores nothing and returns 429 with `Retry-After`.

## Phase 4 checks

Commands were run from the project directory on 2026-10-28.

| Check | Command | Result |
| --- | --- | --- |
| Formatting | `./vendor/bin/sail composer exec pint -- --test` | Pass. |
| Static analysis | `./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress` | Pass. 0 errors. |
| Typecheck | `./vendor/bin/sail npm run types:check` | Pass. |
| Frontend build | `./vendor/bin/sail npm run build` | Pass. The built order form includes the reused-quote sentence. |
| Test suite | `./vendor/bin/sail artisan test --compact` | Pass. 98 tests, 486 assertions, about 7.7 seconds. |
| Live rate limit | `PUT /control/providers/payments` mode `rate_limited`, then `POST /payments` | Pass. HTTP 429, `Retry-After: 45`, then the ledger was reset. |
| Live quote reuse | Authenticated `POST /api/shipping/quotes` before and after shipping `unavailable` | Pass. First response 201 `reused: false`, `USD 7.50`. Second response 200 with the same quote id and `reused: true`. A different city returned 503. `GET /api/products` stayed 200. The simulator was reset afterward. |
| Simulator image | `./vendor/bin/sail build provider-simulator` and `./vendor/bin/sail up -d --no-deps provider-simulator` | Pass. The running simulator returned the new modes. |

## Phase 5 decisions

- The failure lab calls the simulator through the application. The internal token is not returned to the browser and is removed if a control response echoes it. Only `admin@example.com` can open the lab, observability, and Horizon.
- Simulator modes are `normal`, `slow`, `unavailable`, `rate_limited`, `fail_first`, `malformed`, and `response_lost`. Fail-first counts down 503 responses and stores nothing until the count is exhausted. Malformed answers 200 with invalid JSON or a body that omits required fields and stores nothing. Response-lost stores the effect, then waits, so a lookup during the wait can find it. Slow mode still waits before the write.
- Duplicate and out-of-order payment webhooks are queued in the simulator ledger. A background loop in the simulator container signs each body with HMAC-SHA256 and posts it to `http://laravel.test`. Shipping and notification webhook schemas are still rejected by the application.
- Logs are JSON lines. `X-Correlation-Id` is kept when it is a short safe token and is returned on the response. Jobs receive correlation from the outbox payload. The queue worker forgets scoped context before the next job.
- HTTP volume, errors, and latency come from `http_observations`. Provider volume, errors, retries, and latency come from `integration_attempts`. Percentiles stay null until the 15-minute window has five samples. Queue depth is the Redis list length. A missing Redis read is reported as unavailable rather than zero. Circuit state is read from the same Redis hashes the breakers use.
- `GET /up` remains liveness. `GET /ready` requires PostgreSQL and Redis. An unavailable provider is listed and does not fail readiness.

## Phase 5 checks

Commands were run from the project directory on 2026-10-28.

| Check | Command | Result |
| --- | --- | --- |
| Formatting | `./vendor/bin/sail composer exec pint -- --test` | Pass after Pint fixed import order, a fully qualified formatter import, and one quote in the simulator loop. |
| Static analysis | `./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress` | Pass. 0 errors. |
| Typecheck | `./vendor/bin/sail npm run types:check` | Pass. |
| Frontend build | `./vendor/bin/sail npm run build` | Pass. The manifest includes the lab and observability pages. |
| Test suite | `./vendor/bin/sail artisan test --compact` | Pass. 114 tests, 587 assertions, about 8.5 seconds. |
| Migration | `./vendor/bin/sail artisan migrate --no-interaction --force` | Pass. `http_observations` created. |
| Simulator modes | `PUT /control/providers/payments` mode `fail_first`, then `POST /control/reset` | Pass. The mode response named the counted failures. Reset returned every provider to normal. Health stayed `ok`. |
| Readiness | `GET /ready` and `GET /up` | Pass. `/ready` was 200 with database, Redis, and the simulator `ok`. `/up` was 200. |
| Administrator lab | Authenticated session as `admin@example.com` | Pass. `GET /api/lab/providers` was 200, modes were `normal`, and the body did not contain the internal token. The lab HTML included the Inertia component `lab/Index`. |
| Observability | Authenticated `GET /api/observability/summary` | Pass. HTTP 200. Queue depths were 0. The HTTP window had 6 samples and a numeric p50, so the percentile was measured rather than filled in. |
| Ordinary user | Authenticated session as `demo@example.com` | Pass. `/lab`, `/observability`, and `/api/lab/providers` returned 403. |
| Correlation header | `GET /lab` response | Pass. The response included `X-Correlation-Id`. |
| Webhook worker | `ps` inside `provider-simulator` | Pass. The container was running `frankenphp` and `php /app/bin/deliver-webhooks.php`. |

## Phase 6 decisions

- Portfolio text stays in English. `README.md` is the only README. No license file was added.
- Pattern notes in `docs/patterns/` point at the classes and tests that implement the twelve patterns. Scenario guides in `docs/scenarios/` name the PHPUnit method that covers each acceptance case.
- Two acceptance gaps had configuration or recovery docs but no direct test: two HTTP 503 payment responses followed by success, and a shipment timeout that keeps the paid order and stops at the attempt budget. Those tests were added to `tests/Feature/OrderFlowTest.php`.
- GitHub Actions has two jobs. `quality` uses PHP 8.4, Node 24, PostgreSQL `postgres:18.6-alpine`, and Redis `redis:8.10.3-alpine`, then runs Pint, PHPStan, the frontend typecheck and build, and PHPUnit. `live-simulator` starts Compose and runs `SimulatorTimeoutTest`, which skips on the quality job because `http://provider-simulator` is not on that runner's network.
- `scripts/cleanup.sh` deletes this project's volumes only after `CLEANUP_CONFIRM=delete-lab-data`. `scripts/stop.sh` does not pass `-v`.
- The login screenshot in `docs/images/login.png` was taken from the running app during the first Phase 6 pass. Password entry was blocked in that pass, so the order, lab, and observability screenshots were taken in a later pass the same day, after `admin@example.com` and `demo@example.com` signed in through the login form.

## Phase 6 checks

Commands were run from the project directory on 2026-10-28, inside the existing Sail stack.

| Check | Command | Result |
| --- | --- | --- |
| New scenarios | `./vendor/bin/sail artisan test --compact --filter=test_two_unavailable_payments_then_succeed_within_the_attempt_budget` and the shipment timeout filter | Pass. 2 tests, 22 assertions. |
| Formatting | `./vendor/bin/sail composer exec pint -- --test` | Pass. |
| Static analysis | `./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress` | Pass. 0 errors. |
| Typecheck | `./vendor/bin/sail npm run types:check` | Pass. |
| Frontend build | `./vendor/bin/sail npm run build` | Pass. The fontaine fallback warning remains. |
| Test suite | `./vendor/bin/sail artisan test --compact` | Pass. 116 tests, 609 assertions, about 8.7 seconds. |
| Demo script | `bash scripts/demo.sh` | Pass. Printed http://127.0.0.1:8080 and the demo accounts. |
| Cleanup guard | `bash scripts/cleanup.sh` | Pass. Exited 1 and printed the confirmation instructions. No volumes were removed. |
| Homepage | `curl -D - http://127.0.0.1:8080` | Pass. HTTP 200, `PHP/8.4.27`, `<html lang="en">`, `X-Correlation-Id` present. |
| Clean clone | Copy without `vendor`, `node_modules`, or `.env`; `bash scripts/setup.sh` with another Compose project name and ports 18080, 15432, 16379, 18090, and 15173 | Pass, later the same day. Fresh migrations, 4 products, 2 users, HTTP 200, `<html lang="en">`. Counts stayed the same after restarting the clone database and web containers. The temporary project was removed with `sail down -v`. The original stack stayed on port 8080 with 2 orders. |
| Login screen | Browser, http://127.0.0.1:8080/login | Pass. Title `Log in - Resilient Orders`. English labels. Screenshot saved to `docs/images/login.png`. |
| Authenticated screens | Browser, after signing in as `demo@example.com` and `admin@example.com` | Pass, later the same day. Orders list and order `01a183a7` showed USD totals, UTC times, a completed timeline, and three successful provider attempts. `/lab` showed a reachable simulator in `normal` mode. `/observability` showed 23 HTTP samples, p50 41 ms and p95 98 ms, closed circuits, and empty inbox and outbox counts. Saved as `docs/images/orders.png`, `order.png`, `order-timeline.png`, `lab.png`, and `observability.png`. |

The GitHub Actions workflow was not executed on GitHub in this session. The Sail commands above are the local equivalent of the quality job's Pint, PHPStan, typecheck, build, and PHPUnit steps. They used the running PostgreSQL 18 and Redis 8 containers. The live simulator job was not started as a separate Compose project.

## Follow-up checks

Commands were run from the project directory on 2026-10-28, inside the existing Sail stack.

| Check | Command | Result |
| --- | --- | --- |
| Formatting | `./vendor/bin/sail composer exec pint` on the isolation test, the queue job, the simulator test, and `Ledger.php` | Pass. |
| Worker isolation | `./vendor/bin/sail artisan test --compact --filter=BulkheadIsolationTest` | Pass. One notification worker stayed busy for 5 seconds. The payment worker finished during that hold, and the second notification stayed on the notification queue. |
| Concurrent charge | `./vendor/bin/sail artisan test --compact --filter=ProviderSimulatorTest` | Pass, together with the isolation and configuration tests: 15 tests, 89 assertions, about 5.7 seconds. Two processes stored one charge for one key. |

## Limitations

- A clean clone was bootstrapped beside this stack on 2026-10-28. The first attempt kept `name: laravel-resilience-lab` in `compose.yaml`, so Compose recreated the already running containers and mounted the clone directory. The named database volume was kept. Counts stayed at 4 products, 2 users, and 2 orders, and `./vendor/bin/sail up -d --wait` from the original directory restored port 8080 and the original mount. A second attempt changed only the clone's project name to `resilience-lab-clone` and used ports 18080, 15432, 16379, 18090, and 15173. That stack migrated, seeded 4 products and 2 users, returned HTTP 200 with `<html lang="en">`, and kept those counts after the database and web containers were restarted. The temporary project was then removed with `sail down -v` from the clone directory. The original volumes and the order count of 2 remained. Setup and start scripts now refuse to operate when this Compose project is mounted from another directory.
- The GitHub Actions workflow file is in the repository and has not been observed running on GitHub.
- Shipping and notification webhook schemas are rejected with HTTP 422. Only `payment.succeeded` and `payment.failed` are applied. The simulator queues payment webhooks only.
- PHPUnit covers queue names, leases, inbox recovery, and reconciliation with the sync driver and PostgreSQL. `horizon-webhooks` is running, but the Redis worker path was not load-tested.
- The login, orders, order detail, failure lab, and observability screens were captured from the running application on 2026-10-28 and saved under `docs/images/`. The observability image shows the upper portion of that page, including HTTP latency and circuit state. The inbox and outbox counts were read from the same page in the browser and were both zero.
- PHPUnit uses the sync queue, which ignores delay. Coordination follow-ups are left pending in those tests. The 45-second `Retry-After` wait is stored on the timeline and honored by the Redis workers, not by the test runner.
- `BulkheadIsolationTest` starts two Redis `queue:work` processes. It does not boot the Compose worker containers, so it does not apply their CPU and memory limits. `BulkheadConfigurationTest` still checks that configuration. PostgreSQL and Redis remain shared. The container walkthrough is `docs/scenarios/isolate-a-notification-backlog.md`.
- The frontend build warns that optimized font fallbacks want the optional `fontaine` package. The build still completes.
- The Sail application image is built locally as `sail-8.4/app`. Its Dockerfile comes from Laravel Sail and starts `FROM ubuntu:24.04`, which Docker resolved to digest `sha256:24737cef17f4e22b1977df7d9a05e77c4e28b7da5b8911f8d8ccda136bf3573c` during the second build.
- No production deployment was attempted, and none is claimed.
