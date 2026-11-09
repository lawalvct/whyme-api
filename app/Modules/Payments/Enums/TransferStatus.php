<?php

namespace App\Modules\Payments\Enums;

/**
 * What a gateway says about a transfer (a payout to a seller).
 */
enum TransferStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Reversed = 'reversed';
    /** The gateway wants an OTP to approve it (Paystack: turn off "Confirm transfers before sending"). */
    case NeedsOtp = 'needs_otp';
    case NotFound = 'not_found';
}
