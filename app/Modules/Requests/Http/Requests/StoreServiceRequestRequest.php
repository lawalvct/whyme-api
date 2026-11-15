<?php

namespace App\Modules\Requests\Http\Requests;

use App\Modules\Requests\Enums\PreferredTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Customer service request input (REQ01, REQ03).
 *
 * Addressed to one provider via either a service `listing_id` or a provider
 * `profile_id`. Contact/payment details in `title` and `description` are checked
 * by ContentGuard in CreateServiceRequest.
 */
class StoreServiceRequestRequest extends FormRequest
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
            'listing_id' => ['nullable', 'string', 'ulid', 'required_without:profile_id', 'prohibits:profile_id'],
            'profile_id' => ['nullable', 'string', 'ulid', 'required_without:listing_id'],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('type', 'service')->where('is_active', true),
            ],
            'location_id' => [
                'required',
                'integer',
                Rule::exists('locations', 'id')->where('is_active', true),
            ],
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'preferred_date' => ['nullable', 'date', 'after_or_equal:today'],
            'preferred_time' => ['nullable', Rule::enum(PreferredTime::class)],
            'budget_min_kobo' => ['nullable', 'integer', 'min:0', 'max:10000000000000'],
            'budget_max_kobo' => [
                'nullable',
                'integer',
                'min:0',
                'max:10000000000000',
                Rule::when($this->filled('budget_min_kobo'), ['gte:budget_min_kobo']),
            ],
            'photo_ids' => ['sometimes', 'array', 'max:20'],
            'photo_ids.*' => ['string', 'ulid', 'distinct'],
            'client_id' => ['nullable', 'string', 'max:64'],
            'client_created_at' => ['nullable', 'date'],
        ];
    }
}
