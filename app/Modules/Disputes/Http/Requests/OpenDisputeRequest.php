<?php

namespace App\Modules\Disputes\Http\Requests;

use App\Modules\Disputes\Enums\DisputeCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OpenDisputeRequest extends FormRequest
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
            'category' => ['required', 'string', Rule::enum(DisputeCategory::class)],
            // What happened, in the buyer's words. No phone numbers or bank details.
            'description' => ['required', 'string', 'min:20', 'max:2000'],
            // How much is affected, in kobo. Leave out for the whole order.
            'amount_kobo' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
