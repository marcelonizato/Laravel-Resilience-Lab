# Architecture

Resilient Orders is one Laravel application. Payments, shipping, notifications, and webhooks run in separate Horizon containers. The provider simulator is a second process with its own SQLite ledger. PostgreSQL and Redis are shared.

Prices are integer USD cents. Timestamps are stored in UTC and shown with an explicit UTC label.

## Normal order

```mermaid
sequenceDiagram
    participant Browser
    participant Web as laravel.test
    participant DB as PostgreSQL
    participant Redis
    participant Pay as horizon-payments
    participant Ship as horizon-shipping
    participant Note as horizon-notifications
    participant Sim as provider-simulator

    Browser->>Web: POST /api/orders plus Idempotency-Key
    Web->>DB: order, items, payment, outbox message
    Web-->>Browser: 202 and order URL
    Web->>Redis: publish orders.placed
    Redis->>Pay: ProcessPayment
    Pay->>Sim: POST /payments with stable key
    Sim-->>Pay: succeeded
    Pay->>DB: payment succeeded and shipment outbox
    Redis->>Ship: CreateShipmentJob
    Ship->>Sim: POST /shipments
    Ship->>DB: shipment created and notification outbox
    Redis->>Note: DeliverNotificationJob
    Note->>Sim: POST /notifications
```

The web process returns before the provider calls finish when Redis workers are running. PHPUnit uses the sync queue, so those calls finish inside the test request.

## Recovery

```mermaid
flowchart TD
    place[Order committed with outbox row]
    redis{Redis accepts the job?}
    pending[Outbox stays pending]
    publish[Scheduler publishes later]
    charge[Worker calls the provider]
    timeout{Payment timeout?}
    unknown[Payment stays unknown]
    reconcile[Lookup by the original key]
    webhook[Signed inbox event]
    oneCharge[One simulator charge]

    place --> redis
    redis -->|no| pending --> publish --> charge
    redis -->|yes| charge
    charge --> timeout
    timeout -->|yes| unknown --> reconcile --> oneCharge
    timeout -->|no| oneCharge
    webhook --> oneCharge
```

A lost payment response does not start a second charge. Reconciliation and `payment.succeeded` both settle the same payment row. Duplicate inbox rows return HTTP 200 and do not apply the effect again.

## Containers

```mermaid
flowchart LR
    subgraph workers [Reserved workers]
        payments[horizon-payments]
        shipping[horizon-shipping]
        notifications[horizon-notifications]
        webhooks[horizon-webhooks]
    end
    web[laravel.test]
    scheduler[scheduler]
    sim[provider-simulator]
    db[(PostgreSQL)]
    redis[(Redis)]

    web --> db
    web --> redis
    scheduler --> db
    scheduler --> redis
    payments --> db
    payments --> redis
    payments --> sim
    shipping --> db
    shipping --> redis
    shipping --> sim
    notifications --> db
    notifications --> redis
    notifications --> sim
    webhooks --> db
    webhooks --> redis
```

Each worker container has its own CPU and memory limit and one queue. PostgreSQL and Redis stay shared, so a saturated database still affects every worker.

## Request path

HTTP enters `laravel.test`. Correlation id middleware accepts a short safe `X-Correlation-Id` or generates one. Authenticated catalog and order routes do not need the simulator. Quote, charge, shipment, and notification calls go out through `SimulatorHttp` with the configured timeouts, then through the Redis circuit, rate limit, and semaphore.

Admin routes for the failure lab and observability allow only `admin@example.com`. The simulator token stays on the server.
