<?php

namespace App\Domain\Payments;

use App\Domain\Orders\InvalidTransitionException;

/**
 * Allowed payment transitions.
 *
 * Success and a definitive decline are terminal. Unknown is settled by
 * reconciliation or a webhook, and an expired processing lease returns to unknown.
 */
final class PaymentTransition
{
    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'pending' => ['processing', 'succeeded', 'failed'],
        'processing' => ['succeeded', 'failed', 'unknown', 'pending', 'needs_review'],
        'unknown' => ['succeeded', 'failed', 'needs_review'],
        'needs_review' => ['pending', 'processing', 'succeeded', 'failed'],
        'succeeded' => [],
        'failed' => [],
    ];

    /**
     * Reject a transition that would regress or skip the payment lifecycle.
     */
    public function assert(PaymentState $from, PaymentState $to): void
    {
        if (! in_array($to->value, self::ALLOWED[$from->value], true)) {
            throw new InvalidTransitionException("Payment cannot move from {$from->value} to {$to->value}.");
        }
    }
}
