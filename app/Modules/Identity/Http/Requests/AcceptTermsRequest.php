<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Models\TermsVersion;
use Illuminate\Foundation\Http\FormRequest;

class AcceptTermsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Only the platform terms are accepted this way; seller terms go with activating selling and buyer terms with checkout.
            'type' => ['required', 'in:'.TermsVersion::TYPE_PLATFORM],
            // The version the person was shown: refused if a newer one has been published since (they must read it).
            'version' => ['required', 'string', 'max:30'],
        ];
    }
}
