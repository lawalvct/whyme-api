<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A Nigerian bank account (NUBAN: 10 digits) and, when saving, the code sent to the seller.
 */
class PayoutAccountRequest extends FormRequest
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
        $saving = $this->isMethod('put');

        return [
            'bank_code' => ['required', 'string', 'max:20'],
            'account_number' => ['required', 'string', 'regex:/^\d{10}$/'],
            'code' => $saving ? ['required', 'string', 'regex:/^\d{6}$/'] : ['prohibited'],
        ];
    }
}
