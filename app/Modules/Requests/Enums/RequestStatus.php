<?php

namespace App\Modules\Requests\Enums;

/**
 * Server-side lifecycle of a service request (REQ02, PRD §5).
 *
 * `held` is for requests ContentGuard wasn't sure about: only the customer and
 * moderators see them until a moderator delivers (`submitted`) or refuses (`rejected`).
 */
enum RequestStatus: string
{
    case Held = 'held';
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case InProgress = 'in_progress';
    case CompletionSubmitted = 'completion_submitted';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';

    /** Whether the addressed provider may see this request. */
    public function isVisibleToProvider(): bool
    {
        return ! in_array($this, [self::Held, self::Rejected], true);
    }

    /** Whether the request is still active (not finished, cancelled, declined or rejected). */
    public function isOpen(): bool
    {
        return in_array($this, [
            self::Held,
            self::Submitted,
            self::Accepted,
            self::InProgress,
            self::CompletionSubmitted,
        ], true);
    }
}
