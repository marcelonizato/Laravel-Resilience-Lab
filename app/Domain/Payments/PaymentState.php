<?php

namespace App\Domain\Payments;

/**
 * Lifecycle of one payment attempt identity.
 *
 * A timeout or lost response becomes Unknown. It is not stored as a decline.
 */
enum PaymentState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Unknown = 'unknown';
    case Succeeded = 'succeeded';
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
            self::Unknown => 'Payment confirmation pending',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Declined',
            self::NeedsReview => 'Needs review',
        };
    }
}
