<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Enums\UploadStatus;
use App\Modules\Media\Models\Upload;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * A listing's photo gallery (LST04, LST05). Photos are the seller's own uploads,
 * in the order sent. A photo belongs to one listing only, so deleting a listing
 * never leaves another listing pointing at its files.
 */
class ListingPhotos
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * Free-plan photo limit per listing (MON01, DEC12: owner-tunable setting).
     */
    public function limit(): int
    {
        return (int) $this->settings->get('listings.max_photos.basic', 5);
    }

    /**
     * Replaces the gallery. Call inside the transaction that holds the listing lock.
     *
     * @param  list<string>  $uploadIds
     * @return bool whether anything changed
     */
    public function replace(Listing $listing, array $uploadIds): bool
    {
        $uploadIds = array_values(array_unique($uploadIds));

        if (count($uploadIds) > $this->limit()) {
            throw new ApiException('too_many_photos', 422,
                fields: ['photo_ids' => [__('errors.too_many_photos', ['limit' => $this->limit()])]],
                data: ['limit' => $this->limit()],
            );
        }

        $uploads = Upload::whereKey($uploadIds)
            ->where('owner_id', $listing->seller_id)
            ->where('purpose', UploadPurpose::ListingPhoto)
            ->where('status', '!=', UploadStatus::Rejected)
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        $takenElsewhere = DB::table('listing_media')
            ->whereIn('upload_id', $uploadIds)
            ->where('listing_id', '!=', $listing->getKey())
            ->exists();

        if (count($uploads) !== count($uploadIds) || $takenElsewhere) {
            throw ApiException::field('upload_invalid', 'photo_ids');
        }

        $current = $this->ids($listing);
        if ($current === $uploadIds) {
            return false;
        }

        DB::table('listing_media')->where('listing_id', $listing->getKey())->delete();
        DB::table('listing_media')->insert(array_map(fn (string $id, int $position) => [
            'listing_id' => $listing->getKey(),
            'upload_id' => $id,
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ], $uploadIds, array_keys($uploadIds)));

        Upload::whereKey($uploadIds)->update(['attached_at' => now()]);
        // Detached photos fall under the orphan retention rule and are pruned.
        Upload::whereKey(array_diff($current, $uploadIds))->update(['attached_at' => null]);

        $listing->unsetRelation('photos');

        return true;
    }

    /**
     * A submission can't reference photos that aren't confirmed (OFF05): still
     * processing is retryable (the app's outbox tries again shortly); rejected
     * needs the seller to replace the photo.
     */
    public function assertSubmittable(Listing $listing): void
    {
        if ($listing->photos()->where('uploads.status', UploadStatus::Rejected)->exists()) {
            throw ApiException::field('photo_rejected', 'photo_ids');
        }
        if ($this->hasProcessing($listing)) {
            throw new ApiException('photos_processing', 425, retryable: true);
        }
    }

    public function hasProcessing(Listing $listing): bool
    {
        return $listing->photos()->where('uploads.status', UploadStatus::Processing)->exists();
    }

    /**
     * Without OCR every new photo is seen by a moderator before it goes public (SAF03, SAF04).
     */
    public function needsReview(Listing $listing): bool
    {
        return $listing->photos()->whereNull('uploads.approved_at')->exists();
    }

    /**
     * Marks the photos a moderator has just seen as approved.
     */
    public function approve(Listing $listing): void
    {
        $ids = $this->ids($listing);
        Upload::whereKey($ids)->whereNull('approved_at')->update(['approved_at' => now()]);
        $listing->unsetRelation('photos');
    }

    /**
     * @return list<string>
     */
    public function ids(Listing $listing): array
    {
        return DB::table('listing_media')
            ->where('listing_id', $listing->getKey())
            ->orderBy('position')
            ->pluck('upload_id')
            ->all();
    }
}
