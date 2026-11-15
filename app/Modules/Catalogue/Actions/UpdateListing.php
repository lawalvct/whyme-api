<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Actions\Concerns\LocksListings;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ContentScreening;
use App\Modules\Catalogue\Support\PhotoLimits;
use App\Modules\Catalogue\Support\ReviewFlags;
use App\Modules\Media\Jobs\SyncPublicMedia;
use App\Modules\Media\Services\Gallery;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Features;
use App\Modules\Taxonomy\Models\Category;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Owner edits. A published listing whose text or photos change is screened again,
 * and goes back to review when review is on, the text looks risky, or it has
 * photos no moderator has seen yet (LST06, SAF04).
 */
class UpdateListing
{
    use LocksListings;

    private const EDITABLE = [
        'category_id', 'location_id', 'title', 'description', 'price_kobo', 'quantity',
        'fulfilment', 'service_area_ids', 'availability_note',
    ];

    public function __construct(
        private readonly ContentScreening $content,
        private readonly Gallery $photos,
        private readonly PhotoLimits $limits,
        private readonly Features $features,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated UpdateListingRequest input (includes version)
     */
    public function handle(Listing $listing, array $data): Listing
    {
        return DB::transaction(function () use ($listing, $data) {
            $fresh = $this->lockFresh($listing);
            // While a moderator is checking it, it can't change under them or be sent again.
            if ($fresh->status === ListingStatus::PendingReview) {
                throw $this->conflict($fresh, 'in_review');
            }
            $this->assertVersion($fresh, (int) $data['version']);

            $changes = Arr::only($data, self::EDITABLE);
            if (isset($changes['category_id'])) {
                $this->assertCategoryMatches($fresh, (int) $changes['category_id']);
            }

            $photosChanged = array_key_exists('photo_ids', $data)
                && $this->photos->replace($fresh, 'photos', $data['photo_ids'] ?? [], $this->limits->listing($fresh->seller, $fresh->kind), 'photo_ids');

            // The refund policy has its own review: changing it never sends the listing back to review.
            if (array_key_exists('refund_policy', $data)) {
                app(SaveRefundPolicy::class)->handle($fresh, $data['refund_policy']);
                $fresh->unsetRelation('refundPolicy');
            }

            $fresh->fill($changes);
            if (! $fresh->isDirty() && ! $photosChanged) {
                return $fresh;
            }

            $fresh->refreshSearchText();

            if ($fresh->status === ListingStatus::Published) {
                $scan = $this->content->screen($fresh);
                $newPhotos = $this->photos->needsReview($fresh);
                if (! $scan->isAllowed() || $newPhotos || $this->features->enabled('listings_require_review')) {
                    $fresh->status = ListingStatus::PendingReview;
                    $fresh->moderation_flags = ReviewFlags::from($scan, $newPhotos);
                    $fresh->submitted_at = now();
                }
            }

            $fresh->version++;
            $fresh->save();

            if ($photosChanged) {
                SyncPublicMedia::after($fresh);
            }

            return $fresh;
        });
    }

    private function assertCategoryMatches(Listing $listing, int $categoryId): void
    {
        $matches = Category::whereKey($categoryId)
            ->where('type', $listing->kind->categoryType())
            ->where('is_active', true)
            ->exists();

        if (! $matches) {
            throw ApiException::field('validation_failed', 'category_id');
        }
    }
}
