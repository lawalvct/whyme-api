<?php

namespace App\Modules\Disputes\Enums;

/**
 * How a dispute ends (DSP04). The money moves later: refunds and releases are their
 * own controlled steps, never a side effect of choosing an outcome here.
 */
enum DisputeOutcome: string
{
    /** Everything back to the buyer. */
    case RefundFull = 'refund_full';
    /** Part back to the buyer; the rest can be released to the seller afterwards. */
    case RefundPartial = 'refund_partial';
    /** The seller delivered as agreed: the money can be released. */
    case Release = 'release';
    /** The seller corrects or redoes it; the money stays held and the buyer confirms later. */
    case Rework = 'rework';
    /** The buyer withdrew the report. */
    case Withdrawn = 'withdrawn';

    /** @return list<self> What staff can choose when resolving. */
    public static function staffChoices(): array
    {
        return [self::RefundFull, self::RefundPartial, self::Release, self::Rework];
    }
}
