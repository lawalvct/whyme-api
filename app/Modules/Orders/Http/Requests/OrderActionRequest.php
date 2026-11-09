<?php

namespace App\Modules\Orders\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An order action sends the version the person was looking at, so acting on an
 * out-of-date screen is refused with the current order (OFF06, STA01).
 */
class OrderActionRequest extends FormRequest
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
            'version' => ['required', 'integer', 'min:1'],
            // Shown to the other side in the order history, e.g. "Sent with GIG, arriving Thursday".
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }
}
