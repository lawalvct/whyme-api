<?php

namespace App\Modules\Jobs\Enums;

/**
 * Lifecycle of a job application (JOB03, JOB04, PRD §5).
 *
 * `held` is for applications whose cover note triggered a ContentGuard hold:
 * only the applicant and staff see them until a moderator delivers them
 * (`applied`) or refuses them (`refused`). A refused application never reached
 * the employer; `rejected` is the employer's own decision.
 */
enum ApplicationStatus: string
{
    case Held = 'held';
    case Applied = 'applied';
    case Reviewing = 'reviewing';
    case Shortlisted = 'shortlisted';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Refused = 'refused';
    case Withdrawn = 'withdrawn';

    /** Whether the vacancy's employer may see this application. */
    public function isVisibleToEmployer(): bool
    {
        return ! in_array($this, self::hiddenFromEmployer(), true);
    }

    /**
     * Held (waiting for a moderator) and refused (stopped by one) applications never reach the employer.
     *
     * @return list<self>
     */
    public static function hiddenFromEmployer(): array
    {
        return [self::Held, self::Refused];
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
