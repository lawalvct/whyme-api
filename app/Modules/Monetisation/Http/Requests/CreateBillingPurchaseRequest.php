<?php

namespace App\Modules\Monetisation\Http\Requests;

use App\Modules\Monetisation\Enums\BillingSku;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateBillingPurchaseRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sku = BillingSku::tryFrom((string) $this->input('sku'));

        return [
            'sku' => ['required', Rule::enum(BillingSku::class)],
            'listing_id' => [
                $sku?->kind() === 'featured_placement' ? 'required' : 'nullable',
                'string',
                'ulid',
            ],
            'vacancy_id' => ['nullable', 'string', 'ulid'],
            'expected_price_kobo' => ['nullable', 'integer', 'min:0'],
            'gateway' => ['nullable', 'string', Rule::in(['paystack', 'flutterwave', 'nomba'])],
            'client_id' => ['nullable', 'uuid'],
        ];
    }
}
