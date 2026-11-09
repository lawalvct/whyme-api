<?php

namespace App\Modules\Disputes\Enums;

/**
 * PRD §5 "Dispute": open, evidence requested, under review, resolved, appealed, closed.
 * Appeals aren't offered yet: whether an appeal pauses the outcome is an open decision (DSP04).
 */
enum DisputeState: string
{
    case Open = 'open';
    case EvidenceRequested = 'evidence_requested';
    case UnderReview = 'under_review';
    case Resolved = 'resolved';
    case Appealed = 'appealed';
    /** Withdrawn by the buyer, or closed by staff without an outcome. */
    case Closed = 'closed';

    /** Still being handled: the order's money stays held. */
    public function isActive(): bool
    {
        return in_array($this, [self::Open, self::EvidenceRequested, self::UnderReview, self::Appealed], true);
    }
}
