<?php

namespace App\Modules\Catalogue\Enums;

/**
 * draft → pending_review (when review applies) → published → paused / expired,
 * with rejected and hidden set by moderators (LST06). Removed listings are
 * soft-deleted and stay as tombstones for offline caches (OFF06).
 */
enum ListingStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Published = 'published';
    case Paused = 'paused';
    case Rejected = 'rejected';
    case Hidden = 'hidden';
    case Expired = 'expired';
    case Removed = 'removed';

    /** Counts against the plan's listing cap (MON04). */
    public function usesSlot(): bool
    {
        return $this === self::Published || $this === self::PendingReview;
    }

    /** States the owner may submit (or resubmit) for publication from. */
    public function canSubmit(): bool
    {
        return in_array($this, [self::Draft, self::Rejected, self::Paused, self::Expired], true);
    }
}
