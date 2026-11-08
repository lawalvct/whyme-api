<?php

namespace App\Modules\Orders\Http\Requests;

use App\Modules\Payments\Services\Gateways;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PayOrderRequest extends FormRequest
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
            // Paystack only for now; Flutterwave and Nomba join behind the same contract.
            'gateway' => ['nullable', 'string', Rule::in(Gateways::ENABLED)],
        ];
    }
}
