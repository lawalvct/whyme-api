<?php

namespace App\Modules\Jobs\Enums;

/**
 * Lifecycle of a job application (JOB03, JOB04, PRD §5).
 *
 * `held` is for applications whose cover note triggered a ContentGuard hold:
 * only the applicant and staff see them until reviewed.
 */
enum ApplicationStatus: string
{
    case Held = 'held';
    case Applied = 'applied';
    case Reviewing = 'reviewing';
    case Shortlisted = 'shortlisted';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    /** Whether the vacancy's employer may see this application. */
    public function isVisibleToEmployer(): bool
    {
        return $this !== self::Held;
    }

    /** Whether the application is still active (not accepted, rejected or withdrawn). */
    public function isOpen(): bool
    {
        return in_array($this, [
            self::Held,
            self::Applied,
            self::Reviewing,
            self::Shortlisted,
        ], true);
    }
}
