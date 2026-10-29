<?php

namespace App\Webhooks;

/**
 * Processing state of one validated webhook stored in the inbox.
 */
enum WebhookState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Processed = 'processed';
    case Quarantined = 'quarantined';
}
