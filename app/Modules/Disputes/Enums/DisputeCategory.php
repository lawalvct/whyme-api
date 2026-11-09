<?php

namespace App\Modules\Disputes\Enums;

/**
 * What went wrong (DSP02).
 */
enum DisputeCategory: string
{
    case NotDelivered = 'not_delivered';
    case WrongOrIncomplete = 'wrong_or_incomplete';
    case Quality = 'quality';
    case RefundDisagreement = 'refund_disagreement';
    /** The seller asked to be paid outside WHY ME. */
    case OutsidePayment = 'outside_payment';
    case Other = 'other';
}
