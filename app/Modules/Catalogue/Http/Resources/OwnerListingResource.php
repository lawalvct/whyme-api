<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\MediaUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The seller's view of their own listing: status, the reason it was refused,
 * and the version to send with the next edit (OFF06).
 *
 * @mixin Listing
 */
class OwnerListingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $urls = MediaUrls::make();

        /** @var list<array{id: string, status: string, approved: bool, width: int|null, height: int|null, urls: array{large: string|null, medium: string|null, thumb: string|null}}> $photos */
        $photos = $this->photos->map(fn (Upload $photo) => [
            'id' => $photo->id,
            'status' => $photo->status->value,
            'approved' => $photo->approved_at !== null,
            'width' => $photo->width,
            'height' => $photo->height,
            'urls' => $urls->signedSet($photo),
        ])->values()->all();

        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'status_reason' => $this->status_reason,
            'moderation_flags' => $this->moderation_flags ?? [],
            'category_id' => $this->category_id,
            'location_id' => $this->location_id,
            'title' => $this->title,
            /** The public address once published: /listings/{slug}. */
            'slug' => $this->slug,
            'description' => $this->description,
            'price_kobo' => $this->price_kobo,
            'currency' => $this->currency,
            'quantity' => $this->quantity,
            'fulfilment' => $this->fulfilment ?? [],
            'service_area_ids' => $this->service_area_ids ?? [],
            'availability_note' => $this->availability_note,
            /** The seller's returns policy and WHY ME's review of it. Null when there isn't one. */
            'refund_policy' => $this->refundPolicy === null ? null : [
                'accepts_returns' => $this->refundPolicy->accepts_returns,
                'return_days' => $this->refundPolicy->return_days,
                'conditions' => $this->refundPolicy->conditions,
                /** @var 'pending'|'approved'|'rejected' */
                'state' => $this->refundPolicy->state,
                'review_note' => $this->refundPolicy->review_note,
            ],
            'photos' => $photos,
            'version' => $this->version,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'is_featured' => $this->isFeatured(),
            'featured_until' => $this->featured_until?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
