<?php

namespace App\Modules\Discovery\Http\Requests;

use App\Modules\Catalogue\Http\Requests\ListingFiltersRequest;

class SearchListingsRequest extends ListingFiltersRequest
{
    /**
     * Deep pages of keyword results are rarely useful and cost the most to compute.
     */
    public const MAX_PAGE = 25;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
        ];
    }
}
