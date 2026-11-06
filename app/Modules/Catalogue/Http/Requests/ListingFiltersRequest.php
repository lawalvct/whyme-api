<?php

namespace App\Modules\Catalogue\Http\Requests;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Browse and search filters (UX05). Choosing an LGA includes the areas inside
 * it; choosing the state includes everything in it.
 */
class ListingFiltersRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['nullable', Rule::enum(ListingKind::class)],
            'category_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array{kind: string|null, category_id: int|null, location_ids: list<int>|null, min_price: int|null, max_price: int|null}
     */
    public function filters(): array
    {
        $location = $this->validated('location_id');

        return [
            'kind' => $this->validated('kind'),
            'category_id' => $this->integerOrNull('category_id'),
            'location_ids' => $location === null ? null : app(TaxonomySnapshot::class)->locationWithDescendants((int) $location),
            'min_price' => $this->integerOrNull('min_price'),
            'max_price' => $this->integerOrNull('max_price'),
        ];
    }

    private function integerOrNull(string $key): ?int
    {
        $value = $this->validated($key);

        return $value === null ? null : (int) $value;
    }
}
