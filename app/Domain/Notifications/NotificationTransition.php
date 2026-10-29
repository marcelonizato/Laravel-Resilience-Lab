<?php

namespace App\Domain\Notifications;

use App\Domain\Orders\InvalidTransitionException;

/**
 * Allowed notification transitions.
 *
 * A failed notification can return to pending only through manual redispatch.
 * That keeps the same provider identity and does not change payment or shipment state.
 */
final class NotificationTransition
{
    /**
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'pending' => ['processing'],
        'processing' => ['sent', 'failed', 'pending'],
        'sent' => [],
        'failed' => ['pending'],
    ];

    /**
     * Reject a transition that would regress a recorded notification.
     */
    public function assert(NotificationState $from, NotificationState $to): void
    {
        if (! in_array($to->value, self::ALLOWED[$from->value], true)) {
            throw new InvalidTransitionException("Notification cannot move from {$from->value} to {$to->value}.");
        }
    }
}
