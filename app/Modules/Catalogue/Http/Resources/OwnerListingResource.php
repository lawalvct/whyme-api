<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Models\Listing;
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
            'description' => $this->description,
            'price_kobo' => $this->price_kobo,
            'currency' => $this->currency,
            'quantity' => $this->quantity,
            'fulfilment' => $this->fulfilment ?? [],
            'service_area_ids' => $this->service_area_ids ?? [],
            'availability_note' => $this->availability_note,
            'version' => $this->version,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
