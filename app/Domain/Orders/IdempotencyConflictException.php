<?php

namespace App\Domain\Orders;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Raised when an Idempotency-Key is reused with a different payload.
 */
final class IdempotencyConflictException extends HttpException
{
    /**
     * Create a 409 response for a conflicting idempotency key.
     */
    public function __construct(string $message = 'This Idempotency-Key was already used with a different request payload.')
    {
        parent::__construct(409, $message);
    }
}
