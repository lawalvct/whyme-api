<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Http\Requests\ListingFiltersRequest;
use App\Modules\Catalogue\Http\Resources\PublicListingResource;
use App\Modules\Catalogue\Models\Listing;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Guest browsing (UX05): published listings only, newest first, filtered by kind,
 * category, area and price. Keyword search is GET /search/listings.
 */
class PublicListingController
{
    public function index(ListingFiltersRequest $request): AnonymousResourceCollection
    {
        $listings = Listing::published()
            ->with(['category', 'location', 'seller', 'photos'])
            ->matching($request->filters())
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return PublicListingResource::collection($listings);
    }

    public function show(string $listing): PublicListingResource
    {
        return PublicListingResource::make(
            Listing::published()->with(['category', 'location', 'seller', 'photos'])->findOrFail($listing),
        );
    }
}
