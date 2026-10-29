# Laravel Resilience Lab

Resilient Orders is a small demonstration store used to learn and inspect resilience patterns in Laravel. The tagline is: build applications that keep working when dependencies fail.

Author: Marcelo Nizato.

This repository is a development and teaching project. It is not a production deployment, and it does not process real payments.

A project license has not been chosen. This repository does not add a `LICENSE` file. The Laravel Vue starter kit that bootstrapped the application remains under its upstream MIT license.

## Prerequisites

The host needs:

- Docker Engine
- Docker Compose v2 (`docker compose`)
- Git
- a shell

PHP, Composer, Node, npm, PostgreSQL, and Redis are not required on the host. Composer dependencies are installed with a pinned PHP 8.4 Composer image when `vendor/bin/sail` is missing. After that, Sail runs application commands.

## Versions

| Component       | Version                                                |
| --------------- | ------------------------------------------------------ |
| Laravel         | 13.39.0                                                |
| PHP             | 8.4.27 (Sail runtime `sail-8.4/app`, base `ubuntu:24.04`, Node 24.22.1) |
| Laravel Sail    | 1.69.0                                                 |
| PostgreSQL      | `postgres:18.6-alpine`                                 |
| Redis           | `redis:8.10.3-alpine`                                  |
| Laravel Horizon | 5.50.1                                                 |
| Inertia Laravel | 3.5.2                                                  |
| Vue             | 3.5.44 with Inertia Vue 3.9.1                          |
| Tests           | PHPUnit 12.5.42                                        |
| Static analysis | Larastan 3.13.2 and Laravel Pint 1.32.1                |

The official Vue starter kit ships PHPUnit, so this project uses PHPUnit rather than Pest. Frontend package versions are pinned in `package-lock.json` after the first install.

The one-time Composer bootstrap image is pinned by digest because `laravelsail/php84-composer` publishes only a `latest` tag:

`laravelsail/php84-composer@sha256:a2716e93e577c80bca7551126056446c1e06cb141af652ee6932537158108400`

## Bootstrap

From a fresh clone:

```bash
bash scripts/setup.sh
```

The script is safe to run again. It keeps an existing `.env`, generates `APP_KEY` only when that value is empty, applies pending migrations, and re-runs idempotent seeders. It does not delete Docker volumes.

Equivalent manual steps, after `vendor/bin/sail` exists:

```bash
test -f .env || cp .env.example .env
./vendor/bin/sail up -d --build --wait
# Generate a key only when APP_KEY is empty. Do not rotate an existing key.
./vendor/bin/sail artisan key:generate --no-interaction --force
./vendor/bin/sail artisan migrate --no-interaction --force --seed
./vendor/bin/sail artisan wayfinder:generate --with-form --no-interaction
./vendor/bin/sail npm ci
./vendor/bin/sail npm run build
```

`npm ci` requires `package-lock.json`. Use `npm install` only when that lockfile has not been created yet.

## Local URLs and demo credentials

- Application: http://127.0.0.1:8080
- Demo user: `demo@example.com` / `password`
- Horizon administrator: `admin@example.com` / `password`

These passwords are public demo credentials. Host ports are bound to `127.0.0.1`. PostgreSQL is published on `127.0.0.1:5432` and Redis on `127.0.0.1:6379`. Change `APP_PORT`, `FORWARD_DB_PORT`, `FORWARD_REDIS_PORT`, or `APP_BIND_ADDRESS` in `.env` if a port is already in use, then start Sail again.

Prices are integer USD cents. The application locale and fallback locale are `en`, and timestamps are stored in UTC.

Sessions use the database so a later Redis outage exercise is not blocked by the session store. Queues and the cache use Redis. The web container runs only the HTTP server and sets `WORKER_ROLE=web`, so it does not start Horizon. Separate containers run the payments, shipping, and notification workers, the scheduler, and the provider simulator. The Horizon dashboard allows `admin@example.com` and refuses the ordinary demo user in every environment.

The provider simulator is available inside Docker at `http://provider-simulator` and on the host at http://127.0.0.1:8090. Its control routes require `PROVIDER_SIMULATOR_TOKEN`. That token is a local demo value and is not sent to the browser.

## Commands

```bash
bash scripts/start.sh
bash scripts/test.sh
bash scripts/demo.sh
bash scripts/stop.sh
```

`scripts/test.sh` runs Pint, PHPStan, the Vue typecheck, the frontend build, and PHPUnit. Stop this project's containers without deleting data with `bash scripts/stop.sh` or `./vendor/bin/sail down`.

`scripts/cleanup.sh` deletes this project's volumes. It runs only when `CLEANUP_CONFIRM=delete-lab-data` is set. `down -v` is not a routine shutdown, and these scripts do not prune other Docker projects.

Individual checks:

```bash
./vendor/bin/sail artisan test
./vendor/bin/sail composer exec pint -- --test
./vendor/bin/sail composer exec phpstan -- analyse --memory-limit=1G --no-progress
./vendor/bin/sail npm run types:check
./vendor/bin/sail npm run build
```

## Architecture

The browser talks to `laravel.test`. Confirming an order writes the order, its items, the payment row, and one outbox message in a single PostgreSQL transaction, then returns HTTP 202. Horizon containers for payments, shipping, notifications, and webhooks each run one supervisor. The scheduler publishes the outbox, scans the webhook inbox, reconciles unknown payments, and recovers expired leases. The provider simulator keeps its own SQLite ledger.

PostgreSQL and Redis are shared by every worker. Queue isolation does not isolate those two dependencies. The diagrams are in `docs/architecture.md`.

Prices are integer USD cents. The application locale is `en`. Timestamps are stored in UTC and labeled UTC in the interface.

## Patterns

| Pattern | Code | Test |
| --- | --- | --- |
| Timeouts | `app/Integrations/Clients/SimulatorHttp.php` | `tests/Feature/SimulatorTimeoutTest.php` |
| Retries | `app/Support/Resilience/RetryDelay.php` | `tests/Unit/RetryDelayTest.php` |
| Idempotency | `app/Domain/Orders/PlaceOrder.php` | `tests/Feature/OrderFlowTest.php` |
| Queues | `config/horizon.php` | `tests/Feature/BulkheadConfigurationTest.php` |
| Circuit breakers | `app/Support/Resilience/CircuitBreaker.php` | `tests/Feature/CircuitAndLimitsTest.php` |
| Fallbacks | `app/Domain/Shipping/RequestShippingQuote.php` | `tests/Feature/IntegrationProtectionTest.php` |
| Rate limits | `app/Support/Resilience/OutboundRateLimit.php` | `tests/Feature/CircuitAndLimitsTest.php` |
| Webhooks | `app/Webhooks/ReceiveWebhook.php` | `tests/Feature/ReliableDeliveryTest.php` |
| Transactional outbox | `app/Outbox/PublishOutboxMessages.php` | `tests/Feature/OutboxConcurrencyTest.php` |
| Bulkheads | `compose.yaml` | `tests/Feature/BulkheadIsolationTest.php` |
| Observability | `app/Observability/ObservabilitySummary.php` | `tests/Feature/ObservabilityTest.php` |
| Failure testing | `tests/Feature/` and `tests/Unit/` | `tests/Feature/SimulatorTimeoutTest.php` |

Each pattern's problem, decision, implementation, tests, and limitations are in `docs/patterns/`.

## Scenarios

Walkthroughs live in `docs/scenarios/`. The index maps every acceptance scenario to a guide and a test. A five-minute demonstration is `docs/demo-script.md`.

Decisions for the outbox and inbox, idempotency, circuit breakers, worker isolation, and observability are in `docs/decisions/`. The HTTP contract is `docs/http/openapi.yaml`. Progress is tracked in `docs/implementation-status.md`. Contribution rules are in `CONTRIBUTING.md`.

## Current scope

Phase 1 provides the Sail environment, English authentication screens, a USD catalog, and the two demo accounts. Phase 2 adds order confirmation with idempotency, a transactional outbox, and payment, shipment, and notification processing on separate queues. Phase 3 adds leased outbox publishing, a signed webhook inbox with a recovery scanner, and payment reconciliation for unknown results. Phase 4 adds circuit breakers, bounded retries that honor `Retry-After`, outbound rate limits, distributed semaphores, and reuse of an unexpired shipping quote. Phase 5 adds the failure lab, the remaining simulator modes, signed webhook delivery from the simulator, correlated JSON logs, and an observability dashboard built from stored measurements. Phase 6 adds the portfolio documents, the pattern catalog, the scenario index, and GitHub Actions jobs that keep PostgreSQL and Redis in the test run.

The provider simulator supports normal, slow, unavailable, rate-limited, fail-first, malformed, and response-lost modes. A slow payment is stored as unknown, with the label "Payment confirmation pending", and does not create a shipment until reconciliation or a webhook confirms the charge. A draft can be saved without a quote, and confirmation stays blocked until a valid quote exists.

Screens captured from http://127.0.0.1:8080 on 2026-10-28. Prices are USD. Times are UTC.

![Log in to Resilient Orders](docs/images/login.png)

![Completed orders for the demo user](docs/images/orders.png)

![Order totals, shipment, and notification state](docs/images/order.png)

![Order timeline and provider attempts](docs/images/order-timeline.png)

![Failure lab with the simulator in normal mode](docs/images/lab.png)

![Observability measurements from stored samples](docs/images/observability.png)

The order screens use `demo@example.com`. The failure lab and observability use `admin@example.com`. A five-minute walkthrough is `docs/demo-script.md`.

## Limitations

- This repository is a local teaching environment. It is not a production deployment and it does not process real payments.
- A project license has not been chosen.
- Shipping and notification webhook schemas are rejected with HTTP 422. Only `payment.succeeded` and `payment.failed` are applied.
- PHPUnit uses the sync queue, which ignores job delay. Redis workers honor `Retry-After`.
- Worker CPU and memory limits do not isolate the shared PostgreSQL and Redis services.
- The live timeout test skips when `http://provider-simulator` is unreachable. GitHub Actions runs that test in a separate job on the Compose network.
- The bulkhead isolation test runs two Redis workers in PHPUnit. Compose CPU and memory limits are checked from configuration. The container walkthrough is `docs/scenarios/isolate-a-notification-backlog.md`.

## Troubleshooting

- `vendor/bin/sail` is missing until `bash scripts/setup.sh` finishes the Composer install. The script uses a pinned PHP 8.4 Composer image, so the host does not need PHP.
- If port 8080, 5432, 6379, or 8090 is already in use, change `APP_PORT`, `FORWARD_DB_PORT`, `FORWARD_REDIS_PORT`, `PROVIDER_SIMULATOR_PORT`, and `VITE_PORT` in `.env`, then run `bash scripts/start.sh`.
- `compose.yaml` pins the project name `laravel-resilience-lab`. A second checkout must change that `name` and the published ports before setup. Otherwise Sail recreates the containers that are already running. `scripts/setup.sh`, `scripts/start.sh`, `scripts/stop.sh`, and `scripts/cleanup.sh` refuse to continue when that project is mounted from a different directory.
- A payment that stays on "Payment confirmation pending" is an unknown result. Reset the simulator from the failure lab, or `POST /control/reset` with `X-Internal-Token`, then let reconciliation or a webhook settle the same payment key.
- Horizon at `/horizon`, the failure lab, and observability return HTTP 403 for `demo@example.com`. Use `admin@example.com`.
- `GET /up` only checks that the PHP process answers. `GET /ready` checks PostgreSQL and Redis. A down simulator is reported there and does not by itself fail readiness.
- `bash scripts/stop.sh` keeps database volumes. To discard local data on purpose, run `CLEANUP_CONFIRM=delete-lab-data bash scripts/cleanup.sh`, then `bash scripts/setup.sh`.
