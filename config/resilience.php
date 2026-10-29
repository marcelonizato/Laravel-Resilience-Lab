<?php

/**
 * Timeouts, attempt budgets, and simulator coordinates for the order flow.
 *
 * Payment timeouts are classified as unknown results by the application.
 * The job timeout stays below the Redis retry_after value.
 */

return [

    'simulator' => [
        'url' => env('PROVIDER_SIMULATOR_URL', 'http://provider-simulator'),
        'token' => env('PROVIDER_SIMULATOR_TOKEN', 'lab-internal-token'),
    ],

    'http' => [
        'connect_timeout' => (float) env('PROVIDER_CONNECT_TIMEOUT', 1),
        'timeout' => (float) env('PROVIDER_TIMEOUT', 3),
    ],

    'quotes' => [
        'ttl_seconds' => (int) env('SHIPPING_QUOTE_TTL', 900),
    ],

    'payments' => [
        'attempt_budget' => 3,
        'reconciliation_minutes' => 15,
    ],

    'operations' => [
        'lease_seconds' => 60,
    ],

    'outbox' => [
        'retention_days' => (int) env('OUTBOX_RETENTION_DAYS', 7),
    ],

    'webhooks' => [
        'tolerance_seconds' => (int) env('WEBHOOK_TOLERANCE_SECONDS', 300),
        'max_bytes' => 65536,
        'secrets' => [
            'payments' => env('WEBHOOK_SECRET_PAYMENTS', 'payments-demo-secret'),
            'shipping' => env('WEBHOOK_SECRET_SHIPPING', 'shipping-demo-secret'),
            'notifications' => env('WEBHOOK_SECRET_NOTIFICATIONS', 'notifications-demo-secret'),
        ],
    ],

    'shipping' => [
        'attempt_budget' => 3,
    ],

    'notifications' => [
        'attempt_budget' => 3,
    ],

    'integration_attempts' => [
        'retention_days' => (int) env('INTEGRATION_ATTEMPT_RETENTION_DAYS', 30),
    ],

    /*
    | Outbound coordination lives in Redis. Inbound HTTP limits use the database
    | cache so a Redis outage does not block order creation or webhook receipt.
    | A provider 429 is not an outage: it does not open a circuit. Local quota
    | and lock deferrals do not consume the provider attempt budget.
    */
    'coordination' => [
        'prefix' => env('RESILIENCE_REDIS_PREFIX', 'resilience:'),
        'circuit' => [
            'failure_threshold' => 5,
            'open_seconds' => 30,
            'probe_lease_seconds' => 15,
        ],
        'retry' => [
            'min_seconds' => 1,
            'max_seconds' => 120,
            'jitter_ratio' => 0.25,
        ],
        'semaphore_lease_seconds' => 30,
        'concurrency_defer_seconds' => 2,
        'limits' => [
            'payments' => ['per_minute' => 60, 'concurrency' => 4],
            'shipping' => ['per_minute' => 10, 'concurrency' => 2],
            'notifications' => ['per_minute' => 30, 'concurrency' => 2],
        ],
    ],

    'inbound' => [
        'per_minute' => 60,
    ],

    'administrators' => [
        'admin@example.com',
    ],

    'observability' => [
        'window_seconds' => 900,
        'minimum_samples' => 5,
        'http_retention_days' => 7,
    ],

];
