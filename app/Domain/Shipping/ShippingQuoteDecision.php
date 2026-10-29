<?php

namespace App\Domain\Shipping;

use App\Models\ShippingQuote;

/**
 * A quote that was just stored, or an unexpired quote reused while the provider is down.
 *
 * Reuse is limited to the same user, city, country, and USD price, and only while
 * the stored expiry is still in the future. An expired quote is not shown as current.
 */
final class ShippingQuoteDecision
{
    /**
     * @param  ShippingQuote  $quote  The quote the caller may confirm.
     * @param  bool  $reused  True when this response did not create a new quote.
     */
    public function __construct(
        public readonly ShippingQuote $quote,
        public readonly bool $reused,
    ) {}
}
