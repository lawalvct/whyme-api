<?php

namespace App\Modules\Catalogue\Enums;

/**
 * draft → pending_review (when review applies) → published, with rejected and
 * hidden set by moderators. Same rules as listings (LST06, SAF06).
 */
enum ProfileStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Published = 'published';
    case Rejected = 'rejected';
    case Hidden = 'hidden';

    /** States the owner may submit (or resubmit) for publication from. */
    public function canSubmit(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }
}
