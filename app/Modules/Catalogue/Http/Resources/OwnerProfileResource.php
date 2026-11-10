<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Models\Profile;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\MediaUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The owner's view of their profile: status, the reason it was refused, the
 * version to send with the next save, and private links to its images.
 *
 * @mixin Profile
 */
class OwnerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $urls = MediaUrls::make();

        $photos = $this->photos->map(fn (Upload $upload) => [
            'id' => $upload->id,
            'status' => $upload->status->value,
            'approved' => $upload->approved_at !== null,
            'width' => $upload->width,
            'height' => $upload->height,
            'urls' => $urls->signedSet($upload),
        ])->values()->all();

        $logo = $this->logo->map(fn (Upload $upload) => [
            'id' => $upload->id,
            'status' => $upload->status->value,
            'approved' => $upload->approved_at !== null,
            'width' => $upload->width,
            'height' => $upload->height,
            'urls' => $urls->signedSet($upload),
        ])->first();

        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'status_reason' => $this->status_reason,
            'moderation_flags' => $this->moderation_flags ?? [],
            'display_name' => $this->display_name,
            /** The public address once published: /p/{slug}. */
            'slug' => $this->slug,
            'category_id' => $this->category_id,
            'location_id' => $this->location_id,
            'about' => $this->about,
            'availability_note' => $this->availability_note,
            'opening_hours' => $this->opening_hours,
            'service_area_ids' => $this->service_area_ids ?? [],
            'years_experience' => $this->years_experience,
            'rate_note' => $this->rate_note,
            'logo' => $logo,
            'photos' => $photos,
            'verified' => $this->isVerified(),
            'version' => $this->version,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
