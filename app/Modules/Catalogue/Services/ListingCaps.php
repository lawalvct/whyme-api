<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Platform\Services\Settings;

/**
 * How many active listings a seller may have (MON01, MON04, PRD §12): Basic is 5 products
 * or 3 services; Vendor Pro / Service Provider Pro raises the cap from settings.
 */
class ListingCaps
{
    public function __construct(private readonly Settings $settings) {}

    public function basicLimit(ListingKind $kind): int
    {
        return (int) $this->settings->get("listings.cap.basic.{$kind->value}", $kind === ListingKind::Product ? 5 : 3);
    }

    public function proLimit(ListingKind $kind): int
    {
        return (int) $this->settings->get("listings.cap.pro.{$kind->value}", $kind === ListingKind::Product ? 50 : 25);
    }

    public function hasActivePro(User $user, ListingKind $kind): bool
    {
        $plan = $kind === ListingKind::Product
            ? Subscription::PLAN_VENDOR_PRO
            : Subscription::PLAN_PROVIDER_PRO;

        return Subscription::active()
            ->where('user_id', $user->getKey())
            ->where('plan', $plan)
            ->exists();
    }

    public function activeSubscription(User $user, ListingKind $kind): ?Subscription
    {
        $plan = $kind === ListingKind::Product
            ? Subscription::PLAN_VENDOR_PRO
            : Subscription::PLAN_PROVIDER_PRO;

        return Subscription::active()
            ->where('user_id', $user->getKey())
            ->where('plan', $plan)
            ->orderByDesc('ends_at')
            ->first();
    }

    public function limitFor(User $user, ListingKind $kind): int
    {
        return $this->hasActivePro($user, $kind)
            ? $this->proLimit($kind)
            : $this->basicLimit($kind);
    }

    public function used(User $user, ListingKind $kind, ?string $exceptListingId = null): int
    {
        return Listing::where('seller_id', $user->getKey())
            ->where('kind', $kind)
            ->whereIn('status', array_filter(ListingStatus::cases(), fn (ListingStatus $s) => $s->usesSlot()))
            ->when($exceptListingId, fn ($q) => $q->whereKeyNot($exceptListingId))
            ->count();
    }
}
