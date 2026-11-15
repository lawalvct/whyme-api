<?php

namespace App\Modules\Monetisation\Http\Resources;

use App\Modules\Monetisation\Models\FeaturedPlacement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin FeaturedPlacement
 */
class FeaturedPlacementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'listing_id' => $this->listing_id,
            'listing_title' => $this->listing?->title,
            'listing_slug' => $this->listing?->slug,
            'listing_status' => $this->listing?->status?->value,
            'term_days' => $this->term_days,
            'status' => $this->status,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
