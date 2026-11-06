<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Http\Resources\PublicListingResource;
use App\Modules\Catalogue\Models\Listing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Guest browsing (UX05): published listings only, filtered by kind, category,
 * location and price. Keyword search arrives with the discovery slice.
 */
class PublicListingController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'kind' => ['nullable', Rule::enum(ListingKind::class)],
            'category_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
        ]);

        $listings = Listing::published()
            ->with(['category', 'location', 'seller'])
            ->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when($filters['location_id'] ?? null, fn ($q, $v) => $q->where('location_id', $v))
            ->when($filters['min_price'] ?? null, fn ($q, $v) => $q->where('price_kobo', '>=', $v))
            ->when($filters['max_price'] ?? null, fn ($q, $v) => $q->where('price_kobo', '<=', $v))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return PublicListingResource::collection($listings);
    }

    public function show(string $listing): PublicListingResource
    {
        return PublicListingResource::make(
            Listing::published()->with(['category', 'location', 'seller'])->findOrFail($listing),
        );
    }
}
