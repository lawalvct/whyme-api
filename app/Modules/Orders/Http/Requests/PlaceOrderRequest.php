<?php

namespace App\Modules\Orders\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * Placing the order: the quote fields, delivery details when it is delivered, and the
 * buyer's acknowledgement of the WHY ME Protected Payment terms (FIN07).
 */
class PlaceOrderRequest extends OrderQuoteRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'delivery' => ['nullable', 'array:location_id,address,note'],
            // Only for delivery (ignored for pickup).
            'delivery.location_id' => ['exclude_unless:fulfilment_method,delivery', 'required_if:fulfilment_method,delivery', 'integer', Rule::exists('locations', 'id')],
            'delivery.address' => ['exclude_unless:fulfilment_method,delivery', 'required_if:fulfilment_method,delivery', 'string', 'min:5', 'max:300'],
            'delivery.note' => ['exclude_unless:fulfilment_method,delivery', 'nullable', 'string', 'max:300'],
            // Must be true: the buyer saw the total, the release conditions and the refund rules.
            'accept_terms' => ['required', 'accepted'],
            // The tap's ID, so a retried request returns the same order (docs/01 §5.2).
            'client_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
