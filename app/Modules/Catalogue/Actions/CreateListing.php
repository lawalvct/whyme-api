<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Support\PhotoLimits;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Saves a new listing as a private draft. Drafts can be created offline and
 * arrive later; `client_id` makes a replayed create return the same draft (OFF05).
 */
class CreateListing
{
    public function __construct(
        private readonly Gallery $photos,
        private readonly PhotoLimits $limits,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreListingRequest input
     */
    public function handle(User $seller, array $data): Listing
    {
        $kind = ListingKind::from($data['kind']);

        if (! $seller->hasCapability($kind->requiredCapability())) {
            throw new ApiException('capability_required', 403, data: ['capability' => $kind->requiredCapability()->value]);
        }

        if (! empty($data['client_id']) && ($existing = $this->existing($seller, $data['client_id']))) {
            return $existing;
        }

        return DB::transaction(function () use ($seller, $data, $kind) {
            $listing = new Listing([...Arr::except($data, ['photo_ids', 'refund_policy']), 'seller_id' => $seller->getKey()]);
            $listing->refreshSearchText();

            try {
                $listing->save();
            } catch (UniqueConstraintViolationException $e) {
                // Two retries of the same offline create raced: return the one that won.
                return $this->existing($seller, (string) ($data['client_id'] ?? '')) ?? throw $e;
            }

            if (! empty($data['photo_ids'])) {
                $this->photos->replace($listing, 'photos', $data['photo_ids'], $this->limits->listing($seller, $kind), 'photo_ids');
            }
            if (array_key_exists('refund_policy', $data)) {
                app(SaveRefundPolicy::class)->handle($listing, $data['refund_policy']);
            }

            return $listing;
        });
    }

    private function existing(User $seller, string $clientId): ?Listing
    {
        return Listing::where('seller_id', $seller->getKey())->where('client_id', $clientId)->first();
    }
}
