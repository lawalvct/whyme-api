<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Enums\ListingKind;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Services\Settings;

/**
 * How many active listings a seller may have (MON04, PRD §12): Basic is 5 products
 * or 3 services. Pro limits come from entitlements in Phase 4.
 */
class ListingCaps
{
    public function __construct(private readonly Settings $settings) {}

    public function limitFor(User $user, ListingKind $kind): int
    {
        return (int) $this->settings->get("listings.cap.basic.{$kind->value}", $kind === ListingKind::Product ? 5 : 3);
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
