<?php

namespace App\Http\Controllers;

use App\Domain\Shipping\RequestShippingQuote;
use App\Domain\Shipping\ShippingQuoteDecision;
use App\Http\Requests\StoreShippingQuoteRequest;
use App\Support\Money;
use App\Support\Resilience\AgeDisplay;
use App\Support\UtcTimestamp;
use Illuminate\Http\JsonResponse;

/**
 * JSON API for shipping quotes.
 */
class ShippingQuoteController extends Controller
{
    /**
     * Create the quote controller.
     */
    public function __construct(
        private readonly RequestShippingQuote $requestShippingQuote,
        private readonly AgeDisplay $ages,
    ) {}

    /**
     * Request a quote. An unexpired previous quote may be returned when the provider is down.
     */
    public function store(StoreShippingQuoteRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        $city = $request->validated('city');
        $countryCode = $request->validated('country_code');
        $decision = $this->requestShippingQuote->request(
            $user,
            is_string($city) ? $city : '',
            is_string($countryCode) ? $countryCode : '',
        );

        return response()->json(
            $this->payload($decision),
            $decision->reused ? 200 : 201,
        );
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function payload(ShippingQuoteDecision $decision): array
    {
        $quote = $decision->quote;
        $quotedAt = $quote->created_at ?? now();
        $ageSeconds = (int) abs($quotedAt->diffInSeconds(now()));

        return [
            'quote_id' => $quote->id,
            'amount_cents' => $quote->amount_cents,
            'currency' => $quote->currency,
            'amount_display' => Money::format($quote->amount_cents, $quote->currency),
            'expires_at' => UtcTimestamp::iso($quote->expires_at),
            'expires_at_display' => UtcTimestamp::display($quote->expires_at),
            'city' => $quote->city,
            'country_code' => $quote->country_code,
            'reused' => $decision->reused,
            'quoted_at' => UtcTimestamp::iso($quotedAt),
            'quoted_at_display' => UtcTimestamp::display($quotedAt),
            'age_seconds' => $ageSeconds,
            'age_display' => $this->ages->english($ageSeconds),
        ];
    }
}
