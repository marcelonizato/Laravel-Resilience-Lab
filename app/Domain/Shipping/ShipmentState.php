<?php

namespace App\Domain\Shipping;

/**
 * Lifecycle of one shipment operation.
 */
enum ShipmentState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Created = 'created';
    case Failed = 'failed';
    case NeedsReview = 'needs_review';

    /**
     * English label shown in the interface.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Processing => 'Processing',
            self::Created => 'Created',
            self::Failed => 'Failed',
            self::NeedsReview => 'Needs review',
        };
    }
}
