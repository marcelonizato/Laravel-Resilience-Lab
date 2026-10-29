<?php

namespace App\Integrations\Contracts;

use App\Integrations\ProviderResult;

/**
 * Replaceable shipping provider boundary.
 */
interface ShippingGateway
{
    /**
     * Request a shipping price for a destination.
     */
    public function quote(string $city, string $countryCode): ProviderResult;

    /**
     * Create a shipment using a stable idempotency key.
     */
    public function createShipment(string $idempotencyKey, string $orderId, string $city, string $countryCode): ProviderResult;
}
