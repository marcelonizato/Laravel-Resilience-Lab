# Recover an expired processing lease

A worker that stops after claiming a payment and before it records the provider result must not send that charge again. The original result is unknown until reconciliation or a webhook.

## Prerequisites

- `bash scripts/setup.sh` has completed.
- The scheduler is running, or you can run `operations:recover-leases` yourself.

## Action

1. Confirm an order and stop the payments container while a payment is `processing`. That window is short in normal mode. The test forces it by expiring `lease_expires_at` directly.
2. Run the recovery command:

```bash
./vendor/bin/sail artisan test --compact --filter=test_an_expired_payment_lease_becomes_unknown_without_another_charge
```

On a live order that you have already moved to an expired lease in the database, run the scheduler command that this test calls. Read `app/Domain/Payments/RecoverOperationLeases.php` for the payment branch: the state becomes `unknown`, and the gateway is not asked to charge.

## Expected evidence

- The payment is `unknown`.
- No additional provider charge is recorded for that recovery.
- Shipment and notification leases return to `pending` because those calls are safe to repeat with the same provider key.

## Cleanup

Restart a stopped worker without deleting volumes:

```bash
./vendor/bin/sail up -d horizon-payments
```
