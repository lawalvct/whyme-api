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
            /**
             * Returns and refunds, reviewed by WHY ME before buyers see it. null removes it.
             *
             * @var array{accepts_returns: bool, return_days?: int|null, conditions?: string|null}|null
             */
            'refund_policy' => ['sometimes', 'nullable', 'array:accepts_returns,return_days,conditions'],
            'refund_policy.accepts_returns' => ['required_with:refund_policy', 'boolean'],
            'refund_policy.return_days' => ['nullable', 'integer', 'min:1', 'max:30', 'required_if_accepted:refund_policy.accepts_returns'],
            'refund_policy.conditions' => ['nullable', 'string', 'max:500'],
            // The gallery in display order: IDs from POST /uploads. The per-plan limit
            // is a setting, checked by the Gallery; 20 only bounds the request.
            'photo_ids' => ['sometimes', 'array', 'max:20'],
            'photo_ids.*' => ['string', 'ulid', 'distinct'],
        ];
    }
}
