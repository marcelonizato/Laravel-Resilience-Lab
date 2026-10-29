<?php

namespace App\Domain\Notifications;

/**
 * Lifecycle of one order notification.
 *
 * A notification failure does not undo payment or shipment creation.
 */
enum NotificationState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Sent = 'sent';
    case Failed = 'failed';

    /**
     * English label shown in the interface.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Processing => 'Processing',
            self::Sent => 'Recorded',
            self::Failed => 'Not delivered',
        };
    }
}
