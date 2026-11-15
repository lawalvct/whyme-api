<?php

namespace App\Modules\Catalogue\Support;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ProfileKind;
use App\Modules\Identity\Models\User;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Platform\Services\Settings;

/**
 * Plan image limits (MON01, DEC12): owner-tunable settings. Pro plans raise them.
 */
final class PhotoLimits
{
    public function __construct(private readonly Settings $settings) {}

    public function listing(?User $user = null, ?ListingKind $kind = null): int
    {
        if ($user !== null && $this->hasPro($user, $kind)) {
            return (int) $this->settings->get('listings.max_photos.pro', 10);
        }

        return (int) $this->settings->get('listings.max_photos.basic', 5);
    }

    public function profile(?User $user = null, ?ProfileKind $kind = null): int
    {
        if ($user !== null && $this->hasPro($user, $kind?->listingKind())) {
            return (int) $this->settings->get('profiles.max_photos.pro', 16);
        }

        return (int) $this->settings->get('profiles.max_photos.basic', 8);
    }

    public function request(): int
    {
        return (int) $this->settings->get('requests.max_photos.basic', 5);
    }

    private function hasPro(User $user, ?ListingKind $kind = null): bool
    {
        return Subscription::active()
            ->where('user_id', $user->getKey())
            ->when($kind !== null, fn ($q) => $q->where(
                'plan',
                $kind === ListingKind::Product ? Subscription::PLAN_VENDOR_PRO : Subscription::PLAN_PROVIDER_PRO,
            ))
            ->exists();
    }
}
