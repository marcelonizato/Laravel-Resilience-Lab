<?php

namespace App\Outbox;

/**
 * Stable names for events stored in the transactional outbox.
 */
final class OutboxType
{
    public const OrderPlaced = 'orders.placed';

    public const ShipmentRequested = 'shipments.requested';

    public const NotificationRequested = 'notifications.requested';
}
