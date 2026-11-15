<?php

namespace App\Modules\Requests\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A service request action sends the version the person was looking at, so
 * acting on an out-of-date screen is refused with the current request (OFF06).
 */
class ServiceRequestActionRequest extends FormRequest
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
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }
}
