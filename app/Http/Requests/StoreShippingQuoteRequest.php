<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a shipping quote request.
 */
class StoreShippingQuoteRequest extends FormRequest
{
    /**
     * Any authenticated user may request a quote.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'city' => ['required', 'string', 'min:1', 'max:80'],
            'country_code' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'city.required' => 'Enter a city for the shipping quote.',
            'country_code.required' => 'Enter a two-letter country code, such as US or PT.',
            'country_code.regex' => 'The country code must be two letters, such as US or PT.',
        ];
    }
}
