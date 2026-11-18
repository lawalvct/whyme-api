<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\TermsAcceptances;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user's own profile. Never used for public views: those get a
 * separate resource without phone or email (COM01, SAF01).
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'locale' => $this->locale,
            'status' => $this->status->value,
            'version' => $this->version,
            'phone_verified_at' => $this->phone_verified_at?->toIso8601String(),
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            /** Terms to accept now: ["platform"] when a newer version was published (or never accepted). POST /me/terms/accept. */
            'pending_terms' => app(TermsAcceptances::class)->pending($this->resource) ? [TermsVersion::TYPE_PLATFORM] : [],
            'capabilities' => CapabilityResource::collection($this->whenLoaded('capabilities')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
