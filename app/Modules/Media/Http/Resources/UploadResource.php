<?php

namespace App\Modules\Media\Http\Resources;

use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\MediaUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The owner's view of an upload. `urls` are short-lived signed links to the
 * private sizes, present once processing is done.
 *
 * @mixin Upload
 */
class UploadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'purpose' => $this->purpose->value,
            'status' => $this->status->value,
            'rejection_reason' => $this->rejection_reason,
            'width' => $this->width,
            'height' => $this->height,
            'urls' => MediaUrls::make()->signedSet($this->resource),
            'attached' => $this->attached_at !== null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
