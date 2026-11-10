<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Catalogue\Http\Resources\PublicListingResource;
use App\Modules\Catalogue\Http\Resources\PublicProfileResource;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use App\Modules\Taxonomy\Services\TaxonomySnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Guest browsing of businesses and service providers (UX05, LST01): find an
 * electrician in Warri, open their page, see what they offer.
 */
class PublicProfileController
{
    /**
     * Published profiles, newest first. Choosing an LGA includes its areas.
     */
    public function index(Request $request, TaxonomySnapshot $taxonomy): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'kind' => ['nullable', Rule::enum(ProfileKind::class)],
            'category_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
        ]);

        $profiles = Profile::published()
            ->with(['category', 'location', 'media', 'user.capabilities'])
            ->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when($filters['location_id'] ?? null, fn ($q, $v) => $q->whereIn('location_id', $taxonomy->locationWithDescendants((int) $v)))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return PublicProfileResource::collection($profiles);
    }

    /**
     * One published page by its address: the slug, a slug it used before, or its ID. `slug`
     * in the response is the current address; clients redirect there when it differs.
     */
    public function show(string $profile): PublicProfileResource
    {
        return PublicProfileResource::make($this->published($profile));
    }

    /**
     * The profile's published products (business) or services (provider).
     */
    public function listings(string $profile): AnonymousResourceCollection
    {
        $owner = $this->published($profile);

        $listings = Listing::published()
            ->with(PublicListingResource::WITH)
            ->where('seller_id', $owner->user_id)
            ->where('kind', $owner->kind->listingKind())
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->cursorPaginate(20);

        return PublicListingResource::collection($listings);
    }

    /** By slug, a slug it used before, or ID (older links). */
    private function published(string $key): Profile
    {
        return Profile::findForAddress(Profile::published()->with(['category', 'location', 'media', 'user.capabilities']), $key);
    }
}
