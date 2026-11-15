<?php

namespace App\Modules\Requests\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Provider sends or revises a quote on a service request (ORD05).
 */
class SendServiceQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** The `ServiceRequest` version the provider was looking at. */
            'version' => ['required', 'integer', 'min:1'],
            /** The real amount in kobo the provider will accept the job for (at least ₦1). */
            'amount_kobo' => ['required', 'integer', 'min:100', 'max:50000000000'],
            /** What is included in the quote and any conditions. Screened by ContentGuard. */
            'scope' => ['required', 'string', 'min:5', 'max:2000'],
            /** Optional estimate in days to complete the work. */
            'estimated_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ];
    }
}
