<?php

namespace App\Modules\Orders\Http\Requests;

use App\Modules\Orders\Services\Checkout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the buyer wants: which product, how many, pickup or delivery. Never an amount.
 */
class OrderQuoteRequest extends FormRequest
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
            'listing_id' => ['required', 'string', 'ulid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.Checkout::MAX_QUANTITY],
            'fulfilment_method' => ['required', 'string', Rule::in(['pickup', 'delivery'])],
        ];
    }
}
