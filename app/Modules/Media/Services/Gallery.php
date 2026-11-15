<?php

namespace App\Modules\Media\Services;

use App\Modules\Media\Contracts\HasPublicMedia;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Enums\UploadStatus;
use App\Modules\Media\Models\Upload;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The images attached to a listing or profile (LST03, LST04, LST05), and the
 * rules every one of them follows:
 *
 * - only the owner's own photo uploads, never rejected ones, at most `$limit`;
 * - an upload is attached to one place only, so deleting one never leaves
 *   another pointing at its files;
 * - submitting waits for processing (OFF05) and refuses unreadable photos;
 * - without OCR, a photo no moderator has seen sends its owner to review
 *   (SAF03, SAF04), and approving the owner approves its photos.
 */
class Gallery
{
    /**
     * Replaces one collection. Call inside the transaction that holds the owner's lock.
     *
     * @param  list<string>  $uploadIds
     * @param  string  $field  the request field, for error messages
     * @param  UploadPurpose  $purpose  the kind of upload this gallery takes
     * @return bool whether anything changed
     */
    public function replace(Model&HasPublicMedia $owner, string $collection, array $uploadIds, int $limit, string $field, UploadPurpose $purpose = UploadPurpose::ListingPhoto): bool
    {
        $uploadIds = array_values(array_unique($uploadIds));

        if (count($uploadIds) > $limit) {
            throw new ApiException('too_many_photos', 422,
                fields: [$field => [__('errors.too_many_photos', ['limit' => $limit])]],
                data: ['limit' => $limit],
            );
        }

        $usable = Upload::whereKey($uploadIds)
            ->where('owner_id', $owner->mediaOwnerId())
            ->where('purpose', $purpose)
            ->where('status', '!=', UploadStatus::Rejected)
            ->lockForUpdate()
            ->count();

        $takenElsewhere = DB::table('media_attachments')
            ->whereIn('upload_id', $uploadIds)
            ->where(fn (Builder $q) => $q
                ->where('attachable_type', '!=', $owner->getMorphClass())
                ->orWhere('attachable_id', '!=', $owner->getKey())
                ->orWhere('collection', '!=', $collection))
            ->exists();

        if ($usable !== count($uploadIds) || $takenElsewhere) {
            throw ApiException::field('upload_invalid', $field);
        }

        $current = $this->ids($owner, $collection);
        if ($current === $uploadIds) {
            return false;
        }

        $this->attachments($owner)->where('collection', $collection)->delete();
        DB::table('media_attachments')->insert(array_map(fn (string $id, int $position) => [
            'attachable_type' => $owner->getMorphClass(),
            'attachable_id' => $owner->getKey(),
            'collection' => $collection,
            'upload_id' => $id,
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ], $uploadIds, array_keys($uploadIds)));

        Upload::whereKey($uploadIds)->update(['attached_at' => now()]);
        // Detached uploads fall under the orphan retention rule and are pruned.
        Upload::whereKey(array_diff($current, $uploadIds))->update(['attached_at' => null]);

        $owner->unsetRelation('media');
        $owner->unsetRelation('photos');

        return true;
    }

    /**
     * A submission can't reference images that aren't confirmed (OFF05): still
     * processing is retryable (the app's outbox tries again shortly); rejected
     * needs the owner to replace the image.
     */
    public function assertSubmittable(Model&HasPublicMedia $owner, string $field = 'photo_ids'): void
    {
        if ($this->uploads($owner)->where('uploads.status', UploadStatus::Rejected)->exists()) {
            throw ApiException::field('photo_rejected', $field);
        }
        if ($this->hasProcessing($owner)) {
            throw new ApiException('photos_processing', 425, retryable: true);
        }
    }

    public function hasProcessing(Model&HasPublicMedia $owner): bool
    {
        return $this->uploads($owner)->where('uploads.status', UploadStatus::Processing)->exists();
    }

    public function needsReview(Model&HasPublicMedia $owner): bool
    {
        return $this->uploads($owner)->whereNull('uploads.approved_at')->exists();
    }

    /**
     * Marks the images a moderator has just seen as approved.
     */
    public function approve(Model&HasPublicMedia $owner): void
    {
        $this->uploads($owner)->whereNull('uploads.approved_at')->update(['uploads.approved_at' => now()]);
        $owner->unsetRelation('media');
        $owner->unsetRelation('photos');
    }

    /**
     * @return list<string>
     */
    public function ids(Model&HasPublicMedia $owner, string $collection): array
    {
        return $this->attachments($owner)
            ->where('collection', $collection)
            ->orderBy('position')
            ->pluck('upload_id')
            ->all();
    }

    private function attachments(Model $owner): Builder
    {
        return DB::table('media_attachments')
            ->where('attachable_type', $owner->getMorphClass())
            ->where('attachable_id', $owner->getKey());
    }

    private function uploads(Model $owner): Builder
    {
        return DB::table('uploads')->whereIn('uploads.id', $this->attachments($owner)->select('upload_id'));
    }
}
