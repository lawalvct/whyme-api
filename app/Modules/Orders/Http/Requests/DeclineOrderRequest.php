<?php

namespace App\Modules\Orders\Http\Requests;

/**
 * Declining a paid order needs a reason the buyer sees (ORD07).
 */
class DeclineOrderRequest extends OrderActionRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'min:5', 'max:300'],
        ];
    }
}
