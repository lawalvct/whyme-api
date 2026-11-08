<?php

namespace App\Modules\Orders\Enums;

/**
 * Order fulfilment (PRD §5). Payment and funds have their own states; "paid" here means
 * the collection was verified, nothing more. Only the first three are reachable today;
 * the rest arrive with fulfilment (seller acceptance, dispatch, completion, confirmation).
 */
enum FulfilmentState: string
{
    case AwaitingPayment = 'awaiting_payment';
    /** Paid; waiting for the seller to accept. */
    case Paid = 'paid';
    case Accepted = 'accepted';
    case InProgress = 'in_progress';
    /** Sent, or ready for pickup. */
    case Dispatched = 'dispatched';
    case CompletionSubmitted = 'completion_submitted';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
