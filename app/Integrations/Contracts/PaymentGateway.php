<?php

namespace App\Integrations\Contracts;

use App\Integrations\ProviderResult;

/**
 * Replaceable payment provider boundary.
 */
interface PaymentGateway
{
    /**
     * Charge an amount using a stable idempotency key.
     */
    public function charge(string $idempotencyKey, int $amountCents, string $currency, string $orderId): ProviderResult;

    /**
     * Read the provider's record for a key without creating a charge.
     */
    public function lookup(string $idempotencyKey): ProviderResult;
}
