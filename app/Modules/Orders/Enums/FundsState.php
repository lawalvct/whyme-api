<?php

namespace App\Modules\Orders\Enums;

/**
 * Where the buyer's money is (PRD §5 "Funds disposition"). Held money is backed by a
 * ledger posting; release eligibility is not payout success (STA02).
 */
enum FundsState: string
{
    case AwaitingCollection = 'awaiting_collection';
    case Held = 'held';
    case ReleaseEligible = 'release_eligible';
    case PayoutReserved = 'payout_reserved';
    case Released = 'released';
    case RefundReserved = 'refund_reserved';
    case Refunded = 'refunded';
}
