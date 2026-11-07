<?php

namespace App\Modules\Discovery\Http\Requests;

use App\Modules\Catalogue\Enums\ProfileKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchProfilesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'kind' => ['nullable', Rule::enum(ProfileKind::class)],
            'category_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.SearchListingsRequest::MAX_PAGE],
        ];
    }
}
