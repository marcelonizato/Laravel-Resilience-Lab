<?php

namespace App\Domain\Shipping;

use App\Integrations\Contracts\ShippingGateway;
use App\Integrations\ProviderOutcome;
use App\Integrations\ProviderResult;
use App\Models\ShippingQuote;
use App\Models\User;
use App\Observability\IntegrationAttemptRecorder;
use App\Support\Resilience\ProtectedProviderCall;

/**
 * Requests a quote from the shipping provider and stores it for later confirmation.
 *
 * When the provider cannot be called or does not return a USD price, an unexpired
 * quote for the same destination is returned with its age. Otherwise confirmation
 * stays blocked and the caller can still save a draft.
 */
final class RequestShippingQuote
{
    /**
     * Create the quote command.
     */
    public function __construct(
        private readonly ShippingGateway $shipping,
        private readonly IntegrationAttemptRecorder $attempts,
        private readonly ProtectedProviderCall $calls,
    ) {}

    /**
     * Request and store a quote for the authenticated user.
     */
    public function request(User $user, string $city, string $countryCode): ShippingQuoteDecision
    {
        $countryCode = strtoupper($countryCode);
        $call = $this->calls->execute(
            'shipping',
            'quote',
            1,
            fn (): ProviderResult => $this->shipping->quote($city, $countryCode),
        );
        $result = $call->result;
        $currency = $result->body['currency'] ?? null;

        if ($call->attempted && $result !== null) {
            $this->attempts->record($result, 'shipping.quote', null, null, null);
        }

        if (
            $call->attempted
            && $result !== null
            && $result->outcome === ProviderOutcome::Succeeded
            && $result->providerReference !== null
            && $result->amountCents() !== null
            && $currency === 'USD'
        ) {
            $ttl = config('resilience.quotes.ttl_seconds');

            $quote = ShippingQuote::query()->create([
                'user_id' => $user->id,
                'city' => $city,
                'country_code' => $countryCode,
                'amount_cents' => $result->amountCents(),
                'currency' => 'USD',
                'provider_reference' => $result->providerReference,
                'expires_at' => now()->addSeconds(is_numeric($ttl) ? (int) $ttl : 900),
            ]);

            return new ShippingQuoteDecision($quote, false);
        }

        $previous = $this->previousQuote($user, $city, $countryCode);

        if ($previous !== null) {
            return new ShippingQuoteDecision($previous, true);
        }

        throw new ShippingQuoteUnavailableException;
    }

    /**
     * Find a quote that is still safe to show for this destination.
     */
    private function previousQuote(User $user, string $city, string $countryCode): ?ShippingQuote
    {
        return ShippingQuote::query()
            ->where('user_id', $user->id)
            ->where('city', $city)
            ->where('country_code', $countryCode)
            ->where('currency', 'USD')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();
    }
}
