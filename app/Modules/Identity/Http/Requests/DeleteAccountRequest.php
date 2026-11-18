<?php

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleteAccountRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The person types their password again: deletion cannot be undone.
            'password' => ['required', 'string', 'max:128'],
        ];
    }
}
