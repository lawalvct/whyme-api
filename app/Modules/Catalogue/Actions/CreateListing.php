<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Support\SearchText;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Saves a new listing as a private draft. Drafts can be created offline and
 * arrive later; `client_id` makes a replayed create return the same draft (OFF05).
 */
class CreateListing
{
    /**
     * @param  array<string, mixed>  $data  validated StoreListingRequest input
     */
    public function handle(User $seller, array $data): Listing
    {
        $kind = ListingKind::from($data['kind']);

        if (! $seller->hasCapability($kind->requiredCapability())) {
            throw new ApiException('capability_required', 403, data: ['capability' => $kind->requiredCapability()->value]);
        }

        if (! empty($data['client_id'])) {
            $existing = Listing::where('seller_id', $seller->getKey())->where('client_id', $data['client_id'])->first();
            if ($existing) {
                return $existing;
            }
        }

        $listing = new Listing([...$data, 'seller_id' => $seller->getKey()]);
        $listing->search_text = SearchText::from($listing->title, $listing->description);

        try {
            $listing->save();
        } catch (UniqueConstraintViolationException) {
            // Two retries of the same offline create raced: return the one that won.
            return Listing::where('seller_id', $seller->getKey())->where('client_id', $data['client_id'])->firstOrFail();
        }

        return $listing;
    }
}
