<?php

namespace App\Modules\Catalogue\Http\Requests;

use App\Modules\Catalogue\Enums\ListingKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreListingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $kind = ListingKind::tryFrom((string) $this->input('kind'));

        return [
            'client_id' => ['nullable', 'string', 'max:64'],
            'kind' => ['required', Rule::enum(ListingKind::class)],
            'category_id' => [
                'required', 'integer',
                Rule::exists('categories', 'id')->where('is_active', true)->where('type', $kind?->categoryType()->value),
            ],
            ...ListingRules::content(required: true),
        ];
    }
}
