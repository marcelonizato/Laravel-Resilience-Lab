<?php

namespace App\Domain\Orders;

/**
 * Lifecycle of an order, kept separate from payment and shipment state.
 */
enum OrderStatus: string
{
    case Draft = 'draft';
    case Placed = 'placed';

    /**
     * English label shown in the interface.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Placed => 'Placed',
        };
    }
}
