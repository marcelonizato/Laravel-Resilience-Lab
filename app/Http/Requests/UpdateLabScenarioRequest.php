<?php

namespace App\Http\Requests;

use App\Domain\Lab\LabCatalog;
use App\Support\Administrator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a failure-lab scenario change.
 */
class UpdateLabScenarioRequest extends FormRequest
{
    /**
     * Only the seeded administrator may change provider scenarios.
     */
    public function authorize(): bool
    {
        return Administrator::allows($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scenario' => ['required', 'string', Rule::in(LabCatalog::ids())],
            'delay_ms' => ['sometimes', 'integer', 'min:0', 'max:120000'],
            'retry_after_seconds' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'fail_count' => ['required_if:scenario,fail_first', 'integer', 'min:1', 'max:20'],
            'malformed_kind' => ['sometimes', 'string', Rule::in(['invalid_json', 'missing_fields'])],
            'event_id' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'idempotency_key' => ['required_if:scenario,duplicate_webhook,out_of_order_webhook', 'string', 'max:255'],
            'provider_reference' => ['required_if:scenario,duplicate_webhook,out_of_order_webhook', 'string', 'max:255'],
            'amount_cents' => ['required_if:scenario,duplicate_webhook,out_of_order_webhook', 'integer', 'min:0'],
            'event_type' => ['sometimes', 'string', Rule::in(['payment.succeeded', 'payment.failed'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scenario.required' => 'Choose a scenario.',
            'scenario.in' => 'Choose a scenario from the failure lab catalog.',
            'fail_count.required_if' => 'Enter how many requests should fail before the provider recovers.',
            'idempotency_key.required_if' => 'Enter the payment idempotency key that the webhook should name.',
            'provider_reference.required_if' => 'Enter the provider reference that the webhook should name.',
            'amount_cents.required_if' => 'Enter the payment amount in USD cents.',
        ];
    }
}
