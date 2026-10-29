# Isolate a notification backlog

## Prerequisites

- `bash scripts/setup.sh` has completed.
- `horizon-payments` and `horizon-notifications` are running as separate containers.

## Action

1. Put notifications into slow mode with a delay inside the client timeout, so each notification occupies its worker:

```bash
curl -X PUT http://127.0.0.1:8090/control/providers/notifications \
  -H 'Content-Type: application/json' \
  -H 'X-Internal-Token: lab-internal-token' \
  -d '{"mode":"slow","delay_ms":2000}'
```

2. Confirm several orders so notification jobs accumulate.
3. Confirm one more order and watch its payment. The payment is handled by `horizon-payments`, which does not consume the notifications queue.
4. Inspect the containers:

```bash
docker inspect laravel-resilience-lab-horizon-payments-1 --format '{{.HostConfig.NanoCpus}} {{.HostConfig.Memory}}'
docker inspect laravel-resilience-lab-horizon-notifications-1 --format '{{.HostConfig.NanoCpus}} {{.HostConfig.Memory}}'
```

`NanoCpus` is `500000000` and memory is 512 MB for each role. The web container has `WORKER_ROLE=web` and does not run Horizon.

## Expected evidence

- Payment jobs continue while notification jobs are still running.
- A notification failure or delay does not change the payment or the shipment.
- `tests/Feature/BulkheadIsolationTest.php` starts one worker for a slow notification queue and one worker for a payment queue. The payment finishes while the notification worker is still busy, and the second notification stays queued.
- `tests/Feature/BulkheadConfigurationTest.php` checks the queue split and the Compose limits. The isolation test does not boot those containers.

## Cleanup

```bash
curl -X POST http://127.0.0.1:8090/control/reset \
  -H 'X-Internal-Token: lab-internal-token'
```

PostgreSQL and Redis are shared by every worker. A full outage of either one is outside this bulkhead.
