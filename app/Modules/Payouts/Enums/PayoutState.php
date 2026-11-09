<?php

namespace App\Modules\Payouts\Enums;

/**
 * PRD §5 "Payout" plus the two exceptions docs/01 §8.2 names. "Approved" is not "paid":
 * only the gateway's confirmed transfer makes a payout succeeded (FIN05).
 */
enum PayoutState: string
{
    /** The seller saw the breakdown and asked to be paid; WHY ME staff haven't approved yet. */
    case Requested = 'requested';
    /** Above the second-approver limit: waiting for another staff member (§8.3). */
    case PendingApproval = 'pending_approval';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    /** The gateway balance is too low to pay it: finance tops up, then retries. Never rerouted. */
    case NeedsFunding = 'needs_funding';
    /** The gateway returned the money after a transfer (e.g. a closed account). */
    case Reversed = 'reversed';
    /** We can't tell what happened (e.g. the gateway wants an OTP): finance looks. */
    case ReconciliationRequired = 'reconciliation_required';
    /** Withdrawn before any money moved. */
    case Cancelled = 'cancelled';

    /** Waiting for the gateway's final answer. */
    public function isInFlight(): bool
    {
        return in_array($this, [self::Queued, self::Processing], true);
    }

    /** Staff can send it again with the same reference (never a second payment). */
    public function canRetry(): bool
    {
        return in_array($this, [self::Failed, self::NeedsFunding, self::ReconciliationRequired, self::Reversed], true);
    }
}
