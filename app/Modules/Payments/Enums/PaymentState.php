<?php

namespace App\Modules\Payments\Enums;

/**
 * A collection attempt's state (PRD §5 "Collection payment", PAY05). Only a verified
 * gateway answer moves it to succeeded; a browser return never does (PAY04).
 */
enum PaymentState: string
{
    case Created = 'created';
    /** The gateway gave us a checkout page; the buyer hasn't paid yet. */
    case AwaitingPayment = 'awaiting_payment';
    /** The gateway says the payment is in progress (bank transfer, USSD, …). */
    case PendingVerification = 'pending_verification';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    /** We couldn't reach the gateway to check; reconciliation keeps trying. */
    case Unknown = 'unknown';
    /** The gateway's answer doesn't match ours (amount, currency, reversal): finance must look. */
    case ReconciliationRequired = 'reconciliation_required';

    /** Still waiting for a final answer from the gateway. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Created, self::AwaitingPayment, self::PendingVerification, self::Unknown], true);
    }
}
