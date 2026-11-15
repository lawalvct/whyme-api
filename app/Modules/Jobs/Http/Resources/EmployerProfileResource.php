<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\EmployerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployerProfile
 */
class EmployerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_name' => $this->company_name,
            'slug' => $this->slug,
            'location_id' => $this->location_id,
            'location' => [
                'id' => $this->location_id,
                'name' => $this->location?->name,
            ],
            'about' => $this->about,
            'verified' => $this->isVerified(),
            'version' => $this->version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
