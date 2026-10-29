<?php

namespace App\Integrations\Clients;

use App\Integrations\Contracts\NotificationGateway;
use App\Integrations\Contracts\PaymentGateway;
use App\Integrations\Contracts\ShippingGateway;
use App\Integrations\ProviderResult;

/**
 * Simulator-backed provider clients.
 *
 * The internal control token is not used here and is never sent to the browser.
 */
final class SimulatorGateway implements NotificationGateway, PaymentGateway, ShippingGateway
{
    /**
     * Create a gateway that shares one HTTP caller.
     */
    public function __construct(private readonly SimulatorHttp $http) {}

    /**
     * Charge the simulator payment provider.
     */
    public function charge(string $idempotencyKey, int $amountCents, string $currency, string $orderId): ProviderResult
    {
        return $this->http->post('/payments', [
            'idempotency_key' => $idempotencyKey,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'order_id' => $orderId,
        ], ['provider_reference', 'status']);
    }

    /**
     * Read a charge by the same idempotency key used to create it.
     */
    public function lookup(string $idempotencyKey): ProviderResult
    {
        return $this->http->get('/payments/by-key/'.rawurlencode($idempotencyKey), ['provider_reference', 'status']);
    }

    /**
     * Request a simulator shipping quote.
     */
    public function quote(string $city, string $countryCode): ProviderResult
    {
        return $this->http->post('/shipping/quotes', [
            'city' => $city,
            'country_code' => $countryCode,
        ], ['provider_reference', 'amount_cents', 'currency']);
    }

    /**
     * Create a simulator shipment.
     */
    public function createShipment(string $idempotencyKey, string $orderId, string $city, string $countryCode): ProviderResult
    {
        return $this->http->post('/shipments', [
            'idempotency_key' => $idempotencyKey,
            'order_id' => $orderId,
            'city' => $city,
            'country_code' => $countryCode,
        ], ['provider_reference', 'status']);
    }

    /**
     * Deliver a simulator notification.
     */
    public function deliver(string $idempotencyKey, string $orderId, string $message): ProviderResult
    {
        return $this->http->post('/notifications', [
            'idempotency_key' => $idempotencyKey,
            'order_id' => $orderId,
            'message' => $message,
        ], ['status']);
    }
}
