<?php

namespace App\Modules\Catalogue\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * Field rules shared by create and update (LST05). Contact/payment details are
 * checked by ContentGuard when the listing is submitted, not here.
 */
final class ListingRules
{
    /**
     * @return array<string, mixed>
     */
    public static function content(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'location_id' => [$presence, 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'title' => [$presence, 'string', 'min:3', 'max:120'],
            'description' => [$presence, 'string', 'min:10', 'max:5000'],
            'price_kobo' => ['nullable', 'integer', 'min:0', 'max:10000000000000'],
            'quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'fulfilment' => ['nullable', 'array'],
            'fulfilment.*' => ['string', Rule::in(['pickup', 'delivery'])],
            'service_area_ids' => ['nullable', 'array', 'max:50'],
            'service_area_ids.*' => ['integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'availability_note' => ['nullable', 'string', 'max:200'],
            // The gallery in display order: IDs from POST /uploads. The per-plan limit
            // is a setting, checked by ListingPhotos; 20 only bounds the request.
            'photo_ids' => ['sometimes', 'array', 'max:20'],
            'photo_ids.*' => ['string', 'ulid', 'distinct'],
        ];
    }
}
