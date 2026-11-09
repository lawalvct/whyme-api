<?php

namespace App\Modules\Payments\Enums;

/**
 * One refund's state (PRD §5 "Refund", PAY08). Approved or requested is not money
 * returned: only the gateway saying "processed" makes it succeeded.
 */
enum RefundState: string
{
    /** Approved by staff; the gateway hasn't confirmed it received the refund yet. */
    case Requested = 'requested';
    /** The gateway is processing it. */
    case Processing = 'processing';
    /** The gateway needs the buyer's bank account to finish (Paystack "needs-attention"). */
    case NeedsAttention = 'needs_attention';
    case Succeeded = 'succeeded';
    /** Not refunded: the money is back in the gateway balance. Staff can try again. */
    case Failed = 'failed';

    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::Processing, self::NeedsAttention], true);
    }

    /** Counts against what can still be refunded on the payment. */
    public function reservesMoney(): bool
    {
        return $this !== self::Failed;
    }
}
