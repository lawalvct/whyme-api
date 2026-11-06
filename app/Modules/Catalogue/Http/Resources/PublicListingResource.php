<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Services\ListingMediaPublisher;
use App\Modules\Media\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What anyone can see. No phone, email or bank fields exist here at all: buyers
 * contact sellers only through WHY ME chat and checkout (COM01, SAF01). Moderation
 * details and versions stay private to the seller.
 *
 * @mixin Listing
 */
class PublicListingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $publisher = ListingMediaPublisher::make();

        // Only photos a moderator has seen, from the public disk (SAF03).
        /** @var list<array{id: string, width: int|null, height: int|null, urls: array{large: string, medium: string, thumb: string}}> $photos */
        $photos = $this->photos
            ->filter(fn (Upload $photo) => $photo->isPublishable())
            ->map(fn (Upload $photo) => [
                'id' => $photo->id,
                'width' => $photo->width,
                'height' => $photo->height,
                'urls' => $publisher->urls($this->resource, $photo),
            ])->values()->all();

        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'description' => $this->description,
            'price_kobo' => $this->price_kobo,
            'currency' => $this->currency,
            'in_stock' => $this->quantity === null || $this->quantity > 0,
            'fulfilment' => $this->fulfilment ?? [],
            'service_area_ids' => $this->service_area_ids ?? [],
            'availability_note' => $this->availability_note,
            'photos' => $photos,
            'category' => [
                'id' => $this->category_id,
                'slug' => $this->category?->slug,
                'name' => $this->category?->label(),
            ],
            'location' => [
                'id' => $this->location_id,
                'name' => $this->location?->name,
            ],
            'seller' => [
                'id' => $this->seller_id,
                'name' => $this->seller?->name,
            ],
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
