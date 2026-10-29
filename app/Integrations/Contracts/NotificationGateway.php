<?php

namespace App\Integrations\Contracts;

use App\Integrations\ProviderResult;

/**
 * Replaceable notification provider boundary.
 */
interface NotificationGateway
{
    /**
     * Deliver a notification using a stable idempotency key.
     */
    public function deliver(string $idempotencyKey, string $orderId, string $message): ProviderResult;
}
