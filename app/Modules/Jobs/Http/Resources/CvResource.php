<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\Cv;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Cv
 */
class CvResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source->value,
            'title' => $this->title,
            'locale' => $this->locale,
            'mime' => $this->mime,
            'extension' => $this->extension(),
            'size_bytes' => $this->size_bytes,
            'is_default' => $this->is_default,
            'download_url' => $this->signedFileUrl(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
