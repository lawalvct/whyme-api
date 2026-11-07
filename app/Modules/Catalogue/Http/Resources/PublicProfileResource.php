<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Models\Profile;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\PublicMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * What anyone can see of a business or provider (LST03, LST04). There are no
 * phone, email, address or bank fields: buyers contact the owner through WHY ME
 * chat and requests (SAF01). Only images a moderator has seen are included.
 *
 * @mixin Profile
 */
class PublicProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $publisher = PublicMedia::make();

        /** @var list<array{id: string, width: int|null, height: int|null, urls: array{large: string, medium: string, thumb: string}}> $photos */
        $photos = $this->photos
            ->filter(fn (Upload $photo) => $photo->isPublishable())
            ->map(fn (Upload $photo) => [
                'id' => $photo->id,
                'width' => $photo->width,
                'height' => $photo->height,
                'urls' => $publisher->urls($this->resource, $photo),
            ])->values()->all();

        $logo = $this->logo->first(fn (Upload $upload) => $upload->isPublishable());

        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            // For readable web links (/b/{slug}-{id}); the ID is what identifies it.
            'slug' => Str::slug($this->display_name) ?: 'profile',
            'display_name' => $this->display_name,
            'about' => $this->about,
            'availability_note' => $this->availability_note,
            'opening_hours' => $this->opening_hours,
            'service_area_ids' => $this->service_area_ids ?? [],
            'years_experience' => $this->years_experience,
            'rate_note' => $this->rate_note,
            'logo' => $logo ? $publisher->urls($this->resource, $logo) : null,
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
            'verified' => $this->isVerified(),
            'member_since' => $this->user?->created_at?->format('Y'),
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
