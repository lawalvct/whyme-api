<?php

namespace App\Modules\Catalogue\Http\Requests;

use App\Modules\Catalogue\Enums\ProfileKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The whole profile form (PUT). `version` is required once the profile exists.
 * Fields of the other kind are accepted and ignored, so one form model works
 * for both. Contact details are checked by ContentGuard on submit, not here.
 */
class SaveProfileRequest extends FormRequest
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $kind = ProfileKind::tryFrom((string) $this->route('kind'));

        return [
            'version' => ['nullable', 'integer', 'min:1'],
            'display_name' => ['required', 'string', 'min:2', 'max:120'],
            'category_id' => [
                'required', 'integer',
                Rule::exists('categories', 'id')->where('is_active', true)->where('type', $kind?->categoryType()->value),
            ],
            'location_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'about' => ['nullable', 'string', 'max:2000'],
            'availability_note' => ['nullable', 'string', 'max:200'],

            // Business: opening hours by day; an empty day is closed. Up to 3 periods a day.
            'opening_hours' => ['nullable', 'array:'.implode(',', self::DAYS)],
            'opening_hours.*' => ['array', 'max:3'],
            'opening_hours.*.*.open' => ['required', 'date_format:H:i'],
            'opening_hours.*.*.close' => ['required', 'date_format:H:i'],

            // Provider.
            'service_area_ids' => ['nullable', 'array', 'max:50'],
            'service_area_ids.*' => ['integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'years_experience' => ['nullable', 'integer', 'min:0', 'max:60'],
            'rate_note' => ['nullable', 'string', 'max:200'],

            // Images: IDs from POST /uploads. The logo is the profile picture.
            'logo_id' => ['sometimes', 'nullable', 'string', 'ulid'],
            'photo_ids' => ['sometimes', 'array', 'max:20'],
            'photo_ids.*' => ['string', 'ulid', 'distinct'],
        ];
    }

    public function kind(): ProfileKind
    {
        return ProfileKind::from((string) $this->route('kind'));
    }
}
