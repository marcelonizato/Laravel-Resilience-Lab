<?php

namespace App\Domain\Shipping;

use App\Domain\Orders\InvalidTransitionException;

/**
 * Allowed shipment transitions.
 */
final class ShipmentTransition
{
    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'pending' => ['processing'],
        'processing' => ['created', 'failed', 'pending', 'needs_review'],
        'needs_review' => ['pending', 'processing'],
        'created' => [],
        'failed' => [],
    ];

    /**
     * Reject a transition that would regress or skip the shipment lifecycle.
     */
    public function assert(ShipmentState $from, ShipmentState $to): void
    {
        if (! in_array($to->value, self::ALLOWED[$from->value], true)) {
            throw new InvalidTransitionException("Shipment cannot move from {$from->value} to {$to->value}.");
        }
    }
}
