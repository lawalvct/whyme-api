<?php

namespace App\Modules\Monetisation\Http\Requests;

use App\Modules\Catalogue\Enums\ListingKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class KeepListingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::enum(ListingKind::class)],
            'listing_ids' => ['present', 'array', 'max:100'],
            'listing_ids.*' => ['required', 'string', 'ulid', 'distinct'],
        ];
    }
}
