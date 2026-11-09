<?php

namespace App\Modules\Payments\Enums;

/**
 * What a gateway says about a refund when we ask it.
 */
enum RefundStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case NeedsAttention = 'needs_attention';
    case Processed = 'processed';
    case Failed = 'failed';
    case NotFound = 'not_found';
}
