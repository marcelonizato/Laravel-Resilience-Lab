<?php

namespace App\Outbox;

/**
 * Publication state of one transactional outbox message.
 */
enum OutboxState: string
{
    case Pending = 'pending';
    case Publishing = 'publishing';
    case Published = 'published';
    case Quarantined = 'quarantined';
}
