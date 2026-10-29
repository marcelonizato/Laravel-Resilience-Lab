<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates order confirmation, including the Idempotency-Key header.
 */
class StoreOrderRequest extends FormRequest
{
    /**
     * Any authenticated user may confirm an order.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Copy the idempotency header into validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'idempotency_key' => $this->header('Idempotency-Key'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{8,128}$/'],
            'quote_id' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
            'idempotency_key.regex' => 'The Idempotency-Key header must be 8 to 128 characters and use only letters, numbers, dots, underscores, colons, or hyphens.',
            'quote_id.required' => 'A valid shipping quote is required before confirmation.',
            'quote_id.uuid' => 'A valid shipping quote is required before confirmation.',
            'items.required' => 'Add at least one product before confirming the order.',
            'items.*.product_id.distinct' => 'Each product can appear only once on an order.',
        ];
    }

    /**
     * The validated idempotency key.
     */
    public function idempotencyKey(): string
    {
        $key = $this->validated('idempotency_key');

        return is_string($key) ? $key : '';
    }
}
