<?php

namespace App\Domain\Shipping;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Raised when a shipping quote cannot be obtained.
 *
 * The caller may save a draft. Confirmation and charging stay blocked.
 */
final class ShippingQuoteUnavailableException extends HttpException
{
    /**
     * Create a 503 response that explains the draft fallback.
     */
    public function __construct()
    {
        parent::__construct(
            503,
            'A shipping quote is unavailable right now. You can save a draft, but the order cannot be confirmed without a valid quote.',
        );
    }
}
