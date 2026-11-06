<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Models\Listing;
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
