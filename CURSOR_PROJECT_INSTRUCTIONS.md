# Laravel Resilience Lab — Cursor AI Project Instructions

## 1. Mission and execution rules

You are responsible for implementing this complete project. Read this specification before changing files. Deliver working code, run the application, and validate each phase. Suggestions, pseudocode, static mockups, and empty classes are not completed features.

- **Project and repository:** `laravel-resilience-lab`.
- **Demo application:** Resilient Orders.
- **Author:** Marcelo Nizato.
- **Audience:** developers worldwide who want to learn, reproduce, and inspect resilience patterns in Laravel.
- **Purpose:** a public GitHub portfolio project demonstrating reliable integrations and clear engineering decisions.
- **Tagline:** Build applications that keep working when dependencies fail.

Treat this file as requirements, not evidence of existing functionality. Inspect the repository first, preserve user changes, and adapt paths to the existing project. Initialize the application in the current directory if it is empty. Do not publish, push commits, or provision paid services automatically.

Implement the phases in order. Make routine implementation decisions without repeatedly asking for confirmation. Track actual progress, verification results, and blockers in `docs/implementation-status.md`; resume from that document when context is lost. Mark a phase complete only when there is evidence that its acceptance criteria pass. If Docker or network access is unavailable, implement what is possible and state exactly which checks could not run. Never claim an unexecuted test passed.

### 1.1 Mandatory English-only project policy

**The entire project must be in English. This instruction overrides any earlier requirement for Portuguese documentation or bilingual deliverables.**

Use English consistently for:

- All UI text: navigation, buttons, forms, tooltips, empty states, confirmation dialogs, accessibility labels, loading states, and error pages.
- Validation, authentication, authorization, API error messages, emails, notifications, and webhook descriptions.
- Code identifiers, class and method names, database tables and columns, enum values, routes, filenames, comments, PHPDoc, and exception messages.
- Logs, metric descriptions, CLI output, command help, setup scripts, and troubleshooting messages.
- Test names, test descriptions, fixtures, seeded product descriptions, and scenario labels.
- README, architecture documents, pattern explanations, decisions, demo scripts, progress reports, API examples, and contribution guidance.
- Repository metadata, issue/PR templates, and commit messages if explicitly asked to create commits.

Create one English `README.md`. Do not create `README.pt-BR.md` or other translated versions for this scope. If an earlier generated Portuguese README exists, consolidate useful information into the English README and remove obsolete links; preserve unrelated user-authored files and report them rather than deleting them automatically.

Set Laravel's application and fallback locales to `en`, use English Faker data where relevant, and set the document language to `<html lang="en">`. Check starter-kit and dependency-provided user-facing text as well as custom screens. Use clear, natural English suitable for non-native speakers. Preserve proper names such as Marcelo Nizato.

### 1.2 International usability

- Do not require Brazilian identifiers, postal codes, telephone formats, or local payment services.
- Use fictional, neutral demo data. No real customer or card data.
- For this MVP, use USD as the explicit demo currency and integer cents. Display the currency code where ambiguity is possible. Currency conversion and multi-currency checkout are out of scope.
- Store timestamps in UTC and serialize API timestamps as ISO 8601 with an explicit offset. Display human-readable dates with a visible timezone; avoid ambiguous numeric dates.
- Keep English UI language independent of the user's timezone. A timezone selector is optional; clear UTC display is sufficient.
- Do not impose ASCII-only validation on user names. Support Unicode input.
- Include keyboard-accessible controls, form labels, and readable status indicators that do not rely on color alone.
- Do not add a translation framework or language selector solely for this requirement. English is the sole project language for this release.

## 2. Functional scope

Build a small demonstration store:

- Seeded products with integer prices and an explicit currency.
- Authenticated demo users; each order belongs to a user.
- Create orders and inspect their payment, shipment, status, and event timeline.
- Process payments, shipment creation, and notifications asynchronously.
- Request a shipping quote before confirming an order.
- When no valid quote exists, allow saving a draft but prevent confirmation and charging an unknown total.
- An authorized failure-control dashboard for simulated providers.
- An observability dashboard displaying actual collected data.
- Moderate polling for status updates; WebSockets are optional and unnecessary for the MVP.

Out of scope: real payments, card data, complex inventory, multiple sellers, Kubernetes, business microservices, Kafka, and paid infrastructure.

## 3. Required stack and compatibility

- A supported stable Laravel release and compatible PHP version.
- **Docker Engine, Docker Compose v2, and Laravel Sail** as the official local environment.
- PostgreSQL for application persistence.
- Redis for queues, cache, locks, and distributed coordination.
- Laravel Horizon for Redis queues.
- Vue 3, Inertia, and Vite; use a compatible starter kit where helpful.
- Pest or PHPUnit; select one and use it consistently.
- Laravel Pint and compatible static analysis, preferably Larastan.

Before bootstrapping, verify official documentation and compatibility between Laravel, Sail, Horizon, PHP, and the frontend. Record the chosen versions in the README. Do not invent framework APIs or packages. Commit dependency lockfiles as part of the project files; use explicit infrastructure image tags instead of `latest` in the final configuration.

### 3.1 Sail-first development

The host should require only Docker, Compose v2, Git, and basic shell tools. Do not require PHP, Composer, Node, npm, PostgreSQL, or Redis installed on the host.

If necessary, bootstrap Laravel and Composer dependencies through a compatible PHP/Composer container. Document how a fresh clone obtains `vendor/bin/sail`: instructions must not assume Sail exists before dependencies are installed.

After bootstrapping, use Sail for application commands:

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate --seed
./vendor/bin/sail npm ci
./vendor/bin/sail npm run build
./vendor/bin/sail artisan test
./vendor/bin/sail composer exec pint -- --test
./vendor/bin/sail down
```

These are baseline examples. Validate the exact commands against the generated project. Provide `scripts/setup.sh` and equivalent manual instructions. Setup must be repeatable, preserve `.env`, generate an application key only when missing, and never silently delete data. All script output and help must be in English.

### 3.2 Docker services

Extend Sail's Compose configuration; do not replace Sail with a separate environment.

| Service                 | Responsibility                                        |
| ----------------------- | ----------------------------------------------------- |
| `laravel.test`          | Web application and Sail commands                     |
| `pgsql`                 | Application database                                  |
| `redis`                 | Queues and coordination                               |
| `horizon-payments`      | Dedicated payment processing                          |
| `horizon-shipping`      | Dedicated shipment processing                         |
| `horizon-notifications` | Dedicated notification processing                     |
| `horizon-webhooks`      | Dedicated incoming-event processing                   |
| `scheduler`             | Outbox publishing, reconciliation, and inbox recovery |
| `provider-simulator`    | External APIs with independent persistence            |

Horizon services use the application image, code, and Redis connection, with explicitly selected supervisors and queues. Implement and test a setting such as `WORKER_ROLE`; each container must not start every supervisor. Avoid an accidental extra Horizon or `queue:work` process in the web container.

Assign CPU/memory limits and process counts to each worker group, and verify that Compose actually applies them. Different queue names without reserved workers do not implement a bulkhead. PostgreSQL and Redis remain shared dependencies; document that isolation limit.

Use persistent volumes, healthchecks, and health-based dependencies where supported. Workers and the scheduler must recover from dependency restarts. Use Sail-compatible ownership and permissions; avoid root-owned files in the checkout.

Internal URLs use Docker service names, not `localhost`. The simulator sends callbacks to the internal application URL. Expose only required ports, preferably on loopback, and make host ports configurable.

Sail is the development and demonstration environment. Do not present it as a production deployment.

## 4. Architecture and persistence

Use a modular monolith with small controllers, Form Requests for validation, and Actions/Services for business rules. Introduce interfaces at replaceable boundaries such as provider clients, clocks, and jitter generation. Avoid an unnecessary generic repository layer.

Suggested layout:

```text
app/Domain/Orders/
app/Domain/Payments/
app/Domain/Shipping/
app/Domain/Notifications/
app/Integrations/Contracts/
app/Integrations/Clients/
app/Support/Resilience/
app/Outbox/
app/Webhooks/
app/Observability/
app/Jobs/
app/Http/
services/provider-simulator/
resources/js/
docs/patterns/
docs/scenarios/
scripts/
tests/Unit/
tests/Feature/
tests/Integration/
```

Main flow:

1. A user confirms an order with a valid shipping quote and `Idempotency-Key`.
2. One transaction saves the order, its items, and an `OrderPlaced` outbox event.
3. The publisher delivers the event to payment processing.
4. A worker charges the provider using the payment operation's stable idempotency key.
5. A response, reconciliation query, or webhook confirms payment.
6. The transition to paid and the shipment-request event are saved in one transaction.
7. Shipment creation is idempotent; notifications run on their own queue.
8. Each step contributes to the timeline and correlated logs.

Never hold SQL transactions open during HTTP calls. Do not perform HTTP calls in job constructors or model event hooks. Jobs carry identifiers and reload current state.

### 4.1 Minimum data model

Create migrations with foreign keys, indexes, and database constraints:

| Table                   | Required information                                                                                          |
| ----------------------- | ------------------------------------------------------------------------------------------------------------- |
| `products`              | Name, price in cents, currency, active flag                                                                   |
| `orders`, `order_items` | Owner, totals, quote, and price snapshots                                                                     |
| `payment_operations`    | Unique idempotency key, state, provider reference, amount, reconciliation deadline                            |
| `shipments`             | Shipment operation, state, unique external reference when available                                           |
| `idempotency_requests`  | Unique user/scope/key, canonical payload hash, original response                                              |
| `outbox_messages`       | Stable event ID, type, versioned payload, state, attempts, next execution, lease, publication time            |
| `webhook_events`        | Unique provider/external ID, payload, validated signature information, state, lease, attempts, next execution |
| `order_events`          | Readable history with correlations and transitions                                                            |
| `integration_attempts`  | Provider, operation, duration, outcome, HTTP status, correlation, timestamp; enforce retention                |

Include required framework tables for users and failed jobs.

The simulator needs its own durable ledger, independent of the application database. SQLite on a separate volume is acceptable if atomic writes and concurrency are configured and tested. Do not share application business models with the simulator.

Keep order, payment, and shipment states separate. Payment states include `pending`, `processing`, `unknown`, `succeeded`, `failed`, and `needs_review`. Shipment states include `pending`, `processing`, `created`, `failed`, and `needs_review`. Define and document allowed transitions. Old events cannot regress success to pending or failure. A definitive rejection differs from a timeout.

## 5. Requirements for all 12 patterns

### 5.1 Timeouts

- Configure connection and total request timeouts per provider.
- Initial teaching defaults: 1-second connection timeout and 3-second total timeout; make both configurable.
- A payment timeout means an unknown result, not a rejection.
- HTTP execution must fit within the job timeout, and the job timeout must be below `retry_after` with a safety margin. Account for the full job duration, leases, and multiple operations.
- Verify behavior over real HTTP against the slow simulator. `Http::fake()` alone does not prove network timeout behavior.

### 5.2 Retries

- Retry only transient failures and safe/idempotent operations.
- Handle connection failures, timeouts, `429`, and `5xx` according to each integration's policy.
- Do not automatically retry validation errors, authentication errors, or definitive payment declines.
- Honor `Retry-After` in either seconds or HTTP-date format, with documented bounds.
- Use exponential backoff, bounded jitter, and an attempt/time budget.
- Prefer rescheduling asynchronous work to sleeping inside workers.
- Avoid multiplying retries across HTTP clients, middleware, and queues. Designate one retry owner and count actual provider attempts separately from releases caused by locks or rate limits.
- After exhaustion, transition to review or terminal failure as appropriate. Manual redispatch preserves the operation identity.

### 5.3 Idempotency

- Require a validated, length-limited `Idempotency-Key` on `POST /api/orders`.
- Same user, key, and payload: replay the original response without creating another order.
- Same key with a different payload: return `409`.
- Handle concurrent requests using unique constraints and transactional coordination; checking `exists()` before insertion is insufficient.
- Create the payment key once and reuse it for every attempt and reconciliation query.
- The simulator must produce one charge under concurrent requests using the same key.
- A unique job or temporary lock is not a durable idempotency guarantee.

### 5.4 Queues

- Use `payments`, `shipping`, `notifications`, and `webhooks` queues with reserved workers.
- Accept orders quickly, for example with `202` and a tracking URL.
- Jobs may be delivered more than once; business effects must tolerate replay.
- Configure timeouts, deadlines/attempts, backoff, and recovery procedures.
- `afterCommit` does not replace transactional outbox for critical events.

### 5.5 Circuit Breakers

- Implement `closed`, `open`, and `half_open` states shared through Redis per provider/operation.
- Use atomic operations or safe locks for counters, transitions, and probe admission.
- Initial configurable defaults: five consecutive transient failures, 30 seconds open, one concurrent half-open probe.
- A closed-state success resets the failure sequence. A successful probe closes the circuit; a failed probe reopens it.
- Do not count business declines or `422` responses as outages. Document the `429` policy separately.
- An open circuit prevents HTTP calls and reschedules work; it must not fabricate success.
- Test concurrent workers and probe-lease recovery after a worker dies.

### 5.6 Fallbacks and Graceful Degradation

- Catalog and order lookup must not require healthy external providers.
- An unavailable shipping quote permits a draft but blocks confirmation and charging without valid shipping costs.
- Show previous data only when semantically safe, with its age and validity limit.
- A notification failure does not undo payment or shipment creation.
- Use clear English messages such as `Payment confirmation pending` and `Delivery scheduling delayed`.
- Never invent payment, shipment, or notification success as a fallback.

### 5.7 Rate Limits and Concurrency Control

- Apply appropriate inbound limits per user/IP.
- Coordinate outbound per-provider limits through Redis.
- Independently bound simultaneous calls: calls per minute and concurrent calls are different limits.
- Example configurable shipping policy: ten calls per minute and two simultaneous calls.
- Use a distributed semaphore with leases, ownership tokens, and release in `finally`; recover after process failure.
- Prevent simultaneous processing of the same operation while retaining constraints and idempotency as the final safeguards.
- Lock contention or quota exhaustion should reschedule without busy loops or consuming the provider-failure budget.

### 5.8 Resilient Webhooks

- Provide `POST /api/webhooks/{provider}`.
- Verify HMAC against the original body bytes and delivery timestamp using a configurable tolerance.
- Compare signatures in constant time. Use separate provider secrets and never log them.
- Bound payload size and validate event type and schema.
- Persist a validated event in an inbox before returning `2xx`.
- Return `2xx` for a valid duplicate already persisted without replaying effects.
- If persistence fails, do not acknowledge success; allow sender retries.
- Immediate dispatch may accelerate processing, but an inbox scanner must recover pending events after Redis failure or process termination.
- Process events transactionally and idempotently. Handle out-of-order delivery through state/version checks and reconciliation where necessary.
- The simulator signs each delivery with a current delivery timestamp even if the original event is old.
- Exempt only necessary webhook routes from CSRF while retaining signature verification.

### 5.9 Transactional Outbox

- Store the business change and its event in the same PostgreSQL transaction.
- Claim publisher batches with recoverable leases, for example using `FOR UPDATE SKIP LOCKED` inside short transactions.
- Publish outside long-running transactions and mark an event published only after queue acknowledgement.
- If Redis fails, retain pending events and reschedule publication.
- A crash after publication but before marking may cause republication: keep the same event ID and make consumers idempotent.
- Persist consumption deduplication and database mutations in the same transaction. External effects still require provider idempotency.
- Document at-least-once delivery; do not promise exactly-once delivery.
- Include lease recovery, invalid-event quarantine, and safe published-event retention.

### 5.10 Bulkheads and Resource Isolation

- Reserve containers/worker groups for each workload.
- A notification backlog cannot consume payment worker processes.
- Explicitly limit processes, CPU/memory, and outbound concurrency.
- Demonstrate isolation with moderate load: queue slow notifications while payments continue.
- Shared dependencies remain potential contention points. Do not claim complete isolation.

### 5.11 Observability

- Emit structured JSON logs with `correlation_id`, `order_id`, `operation_id`, `event_id`, provider, and attempt where available.
- Propagate correlation through requests, outbox, jobs, HTTP, and webhooks. Clear context between jobs in persistent workers.
- Track request volume, errors, retries, circuit state, and latency p50/p95 when sufficient samples exist.
- Track oldest inbox/outbox event age, queue depth/wait time, and unknown payments.
- Show real measurements with time windows and sample counts; never display decorative metrics as real data.
- Keep order IDs in logs/traces, not unbounded metric labels.
- Do not log secrets, tokens, or entire sensitive payloads.
- Distinguish liveness from readiness. An unavailable external provider must not mark the whole application dead.
- Basic logs and metrics are mandatory. OpenTelemetry and Prometheus are optional extensions.

### 5.12 Testing Failure Scenarios

- Unit tests cover policies, transitions, backoff, and circuit behavior with controlled clocks/jitter.
- Feature tests cover APIs, authorization, idempotency, signatures, inbox, and outbox.
- Use real PostgreSQL and Redis for concurrency, locks, leases, and claims.
- Use real HTTP integration tests for timeout, recovery, and lost responses.
- Do not rely only on in-memory SQLite to verify PostgreSQL-specific behavior.
- Prevent accidental calls to real services. Isolate test databases, Redis prefixes, and simulator ledgers.
- Fast tests should not depend on long sleeps; network scenarios need bounded execution and explicit timeouts.
- Use English test names and descriptions, including failure output.

## 6. Provider simulator

Implement an independent HTTP service in `services/provider-simulator/` with a Dockerfile, basic tests, and durable storage. PHP is acceptable with an appropriate concurrent server. Do not use a single-threaded server that lets one slow request block every provider and invalidate the bulkhead demonstration.

Required endpoints:

- `POST /payments` and `GET /payments/by-key/{key}`.
- `POST /shipping/quotes` and `POST /shipments`.
- `POST /notifications`.
- Internal-token-protected configuration, reset, and ledger inspection endpoints.
- Signed webhook delivery and redelivery using its own scheduler/worker or equivalent mechanism.

| Mode                        | Behavior                                                                                    |
| --------------------------- | ------------------------------------------------------------------------------------------- |
| Normal                      | Valid response and persisted effect                                                         |
| Slow                        | Delay beyond the client's timeout                                                           |
| Unavailable                 | `503` without external side effects                                                         |
| Fail first N                | Fail N requests, then recover                                                               |
| Rate limited                | `429` with `Retry-After`                                                                    |
| Committed but response lost | Persist the charge, then delay the response beyond timeout; lookup and ledger prove success |
| Duplicate webhook           | Redeliver the same event ID                                                                 |
| Out-of-order webhook        | Deliver an older version after a newer version                                              |
| Malformed response          | Invalid JSON or missing required fields                                                     |

Give experiments separate identifiers and resettable state. Prefer deterministic sequences; expose the seed if randomness is used. All provider responses, mode descriptions, and administrative messages must be in English.

The dashboard controls the simulator through the authenticated application backend. Never expose internal tokens to the frontend. Show the active mode and provide an explicit return-to-normal control.

## 7. Interface and endpoints

Required screens:

1. **Orders:** list, creation, and current statuses.
2. **Order Details:** totals, operation states, attempts, and correlated timeline.
3. **Failure Lab:** provider controls, scenario explanations, and expected outcomes.
4. **Observability:** actual metrics, queues, circuits, inbox, and outbox.

Provide routes equivalent to:

```text
GET    /api/products
POST   /api/shipping/quotes
POST   /api/orders
GET    /api/orders
GET    /api/orders/{order}
GET    /api/orders/{order}/timeline
POST   /api/webhooks/{provider}
GET    /api/lab/providers
PUT    /api/lab/providers/{provider}/scenario
POST   /api/lab/reset
GET    /api/observability/summary
```

Add draft-related routes as needed. Document contracts in English using OpenAPI or a versioned HTTP collection. Enforce ownership policies and administrative authorization. Horizon and administrative dashboards must not be accessible to ordinary users.

Validate the English-only policy on both success and failure paths, including Laravel validation defaults, auth screens, 403/404/500 pages, notification templates, CLI output, and simulator responses.

## 8. Required acceptance scenarios

Each scenario needs an appropriate automated test and a reproducible English guide in `docs/scenarios/` covering prerequisites, action, expected evidence, and cleanup. Merely naming a pattern in code is insufficient.

| Scenario                              | Required evidence                                                              |
| ------------------------------------- | ------------------------------------------------------------------------------ |
| Happy path                            | Paid order, one shipment, recorded notification                                |
| Shipping timeout                      | Bounded call, accessible order, rescheduled shipment                           |
| Two `503` responses                   | Eventual success with bounded attempts and delays                              |
| Concurrent requests with the same key | One order and consistent response                                              |
| Same key, different payload           | `409` and no new order                                                         |
| Charge committed but response lost    | Unknown state, reconciliation, exactly one charge in the simulator ledger      |
| Five duplicate webhooks               | One business effect and effective transition                                   |
| Out-of-order webhook                  | Success does not regress                                                       |
| Invalid signature                     | Rejection without processing                                                   |
| Redis down during order creation      | Persisted order/outbox and publication after recovery                          |
| Redis down during webhook receipt     | Persisted inbox and scanner-based recovery                                     |
| Publisher crashes after publishing    | Possible event replay without duplicate effects                                |
| Open circuit                          | No HTTP while open, controlled probe, eventual recovery                        |
| `429`                                 | `Retry-After` honored without a request storm                                  |
| Two workers compete for an operation  | Only permitted effects and recoverable locks/leases                            |
| Large slow-notification backlog       | Payments continue on reserved workers                                          |
| Quote unavailable                     | Draft available; charging prevented                                            |
| Worker restarts during processing     | Recovery without duplicate charges or shipments                                |
| Retry budget exhausted                | Visible terminal/review state and safe manual recovery                         |
| English-only interface                | English success, validation, auth, failure, and empty-state text               |
| International demo data               | Explicit USD, unambiguous timezone display, no required Brazil-specific fields |

Commands must target only this project's containers and data. Never stop all host containers or perform global Docker cleanup. Destructive resets require an explicit option and clear warning; `down -v` is not a routine shutdown command.

Ensure the Redis-outage scenarios actually reach durable database writes: session storage, cache, rate-limit middleware, and metrics must not accidentally block these paths first. Choose and document a dependency policy that preserves the promised behavior without silently bypassing authentication or authorization.

## 9. Implementation phases

### Phase 1 — Environment and foundation

- Inspect the repository and select compatible versions.
- Set up Laravel, Sail, PostgreSQL, Redis, and the frontend.
- Implement container-based bootstrap, `.env.example`, seeders, and demo authentication.
- Configure English locales and English starter-kit screens.
- Verify startup, migrations, frontend build, and a baseline test.

### Phase 2 — Working vertical slice

- Implement models, constraints, transitions, and HTTP contracts.
- Add the durable simulator with normal and timeout modes.
- Implement order creation with basic outbox and idempotency from the start.
- Process payments, shipments, and notifications on separate queues.
- Display the timeline and unknown-result state.

### Phase 3 — Reliable delivery and recovery

- Complete concurrent publishing, leases, and recovery.
- Implement the signed, deduplicated webhook inbox and recovery scanner.
- Add payment reconciliation with a deadline and `needs_review` state.
- Verify Redis outages, duplicated deliveries, and lost responses.

### Phase 4 — Integration protection

- Implement retries, circuit breakers, rate limits, and distributed semaphores.
- Configure Horizon roles, resource limits, and demonstrable bulkheads.
- Finish quote fallback and graceful-degradation behavior.

### Phase 5 — Failure lab and observability

- Build failure controls, deterministic scenarios, and restoration.
- Implement correlated logs, actual metrics, healthchecks, and dashboards.
- Complete container-based end-to-end failure scenarios.
- Review all UI and operational messages for English consistency.

### Phase 6 — Portfolio and final review

- Write the English README, Mermaid diagrams, and actual screenshots if possible.
- Document each pattern's problem, decision, implementation, test, and limitations.
- Run CI-equivalent checks, static analysis, formatting, tests, and builds.
- Verify setup from a clean clone.
- Audit all project-authored documentation, fixtures, scripts, and screens for English-only compliance.

After each phase, record executed commands, outcomes, and limitations. Resolve failures that compromise the next phase before proceeding. Do not stop after writing a plan.

## 10. Documentation and automation

Required deliverables, all in English:

- `README.md` as the single canonical README.
- `CONTRIBUTING.md` explaining setup, checks, and the English-only contribution policy.
- `docs/architecture.md`, including normal processing and recovery.
- `docs/implementation-status.md` reflecting actual progress.
- `docs/patterns/` covering all 12 patterns with real implementation/test links.
- `docs/scenarios/` containing acceptance walkthroughs.
- `docs/decisions/` explaining outbox/inbox, idempotency, circuit breakers, and isolation.
- `docs/demo-script.md` for a five-minute demonstration.
- `.env.example` without real secrets.
- Scripts/instructions for setup, start, test, demo, stop, and explicit cleanup.
- GitHub Actions for tests, Pint, static analysis, and frontend builds.

CI uses container versions equivalent to local development and preserves PostgreSQL/Redis integration coverage. Run integration through Sail/Compose or document the CI job's equivalence. Separate fast checks from slower scenarios without omitting the latter.

The README must cover purpose, prerequisites, bootstrap without host PHP, demo-only credentials, URLs, commands, architecture, a pattern-to-code-to-test map, scenarios, limitations, and troubleshooting. Use global-friendly examples and explicit currency/timezone conventions.

Do not select a license on behalf of the author; record that decision as pending. Do not fabricate passing badges, screenshots, coverage, or performance measurements.

## 11. Definition of done

- [ ] A clean clone runs with Docker and Sail without language runtimes on the host.
- [ ] Data persists across container restarts.
- [ ] Setup is repeatable without silent data loss.
- [ ] Workers and scheduler start through Compose and resume after restarts.
- [ ] The interface is functional, authorized, and backed by real data.
- [ ] All 12 patterns have implementations, explanations, and demonstrable verification.
- [ ] The lost-response scenario proves a single charge.
- [ ] Inbox and outbox recover from queue unavailability.
- [ ] Worker isolation is demonstrated and shared-dependency limits are documented.
- [ ] Concurrency tests use real infrastructure and isolated test data.
- [ ] Builds, tests, formatting, and static analysis have recorded results.
- [ ] There are no real secrets, real payments, or paid dependencies.
- [ ] No essential flow contains placeholders presented as completed behavior.
- [ ] All project-authored code text, UI, errors, notifications, logs, CLI output, fixtures, tests, and documentation are in English.
- [ ] Laravel locale and fallback are `en`; document language is `en`.
- [ ] No Portuguese or bilingual deliverable is required or generated for this scope.
- [ ] Currency and timezone are explicit; no Brazil-specific identifier is required.
- [ ] English-only behavior is checked on failure paths as well as the happy path.

At completion, report implemented features, startup instructions, local URLs/demo credentials, checks performed, and concrete remaining issues. Do not claim the application is production-ready.

## 12. Official references

Verify documentation for the selected versions before using APIs. These references guide implementation but do not replace local validation:

- Laravel Sail: https://laravel.com/docs/sail
- Laravel HTTP Client: https://laravel.com/docs/http-client
- Laravel Queues: https://laravel.com/docs/queues
- Laravel Horizon: https://laravel.com/docs/horizon
- Laravel Cache and Atomic Locks: https://laravel.com/docs/cache
- Laravel Rate Limiting: https://laravel.com/docs/rate-limiting
- Laravel Database Transactions: https://laravel.com/docs/database
- Laravel HTTP Tests: https://laravel.com/docs/http-tests
- Docker Compose: https://docs.docker.com/compose/
- Circuit Breaker: https://learn.microsoft.com/azure/architecture/patterns/circuit-breaker
- Bulkhead: https://learn.microsoft.com/azure/architecture/patterns/bulkhead
- Transactional Outbox: https://docs.aws.amazon.com/prescriptive-guidance/latest/cloud-design-patterns/transactional-outbox.html

## 13. First action for Cursor

Inspect the repository and available tools, create the implementation progress record, and start Phase 1. Continue through the phases until the acceptance criteria are satisfied or a concrete blocker prevents progress. Prioritize simple code, correct behavior, reproducible demonstrations, and clear English throughout the project.
