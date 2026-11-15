<?php

namespace App\Modules\Jobs\Enums;

/**
 * draft → pending_review → published / rejected → closed / expired,
 * with hidden set by moderators (JOB01, JOB06, SAF06).
 */
enum VacancyStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Published = 'published';
    case Rejected = 'rejected';
    case Closed = 'closed';
    case Expired = 'expired';
    case Hidden = 'hidden';

    /** States the employer may submit (or resubmit) for publication from. */
    public function canSubmit(): bool
    {
        return in_array($this, [self::Draft, self::Rejected, self::Closed], true);
    }

    /** States the employer may close early from. */
    public function canClose(): bool
    {
        return in_array($this, [self::Published, self::PendingReview], true);
    }
}
