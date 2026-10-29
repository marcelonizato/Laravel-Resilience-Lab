<?php

namespace App\Webhooks;

/**
 * HTTP result of accepting or rejecting one webhook delivery.
 */
final class WebhookAcceptance
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
    ) {}
}
