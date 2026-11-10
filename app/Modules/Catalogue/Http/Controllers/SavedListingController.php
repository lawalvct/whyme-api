<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Http\Resources\PublicListingResource;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\SavedListing;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Saved items (AT05): listings a person keeps to look at later. The website and the app keep
 * a copy for offline reading and replace it with this list on every sync, so a listing that
 * was taken down or deleted disappears instead of coming back. Saving and unsaving are
 * idempotent, so the offline queue can send them again safely.
 */
class SavedListingController
{
    /**
     * The person's saved listings that are still published, most recently saved first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $ids = SavedListing::where('user_id', $user->getKey())->orderByDesc('created_at')->orderByDesc('id')->pluck('listing_id');

        $listings = Listing::published()->with(PublicListingResource::WITH)->whereIn('id', $ids)->get()
            ->sortBy(fn (Listing $listing) => $ids->search($listing->getKey()))
            ->values();

        return PublicListingResource::collection($listings);
    }

    /**
     * Saves a published listing. Saving it again changes nothing.
     */
    public function store(Request $request, string $listing): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $found = Listing::published()->findOrFail(strtolower($listing));

        $exists = SavedListing::where('user_id', $user->getKey())->where('listing_id', $found->getKey())->exists();
        if (! $exists) {
            if (SavedListing::where('user_id', $user->getKey())->count() >= SavedListing::LIMIT) {
                throw new ApiException('saved_limit', 422);
            }
            SavedListing::firstOrCreate(['user_id' => $user->getKey(), 'listing_id' => $found->getKey()]);
        }

        return response()->json(['data' => ['listing_id' => $found->getKey(), 'saved' => true]]);
    }

    /**
     * Removes a listing from saved items, even one no longer published. Removing it again changes nothing.
     */
    public function destroy(Request $request, string $listing): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        SavedListing::where('user_id', $user->getKey())->where('listing_id', strtolower($listing))->delete();

        return response()->json(['data' => ['listing_id' => strtolower($listing), 'saved' => false]]);
    }
}
