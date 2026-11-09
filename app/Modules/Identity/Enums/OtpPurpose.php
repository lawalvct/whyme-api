<?php

namespace App\Modules\Identity\Enums;

enum OtpPurpose: string
{
    case Register = 'register';
    case ResetPassword = 'reset_password';
    case NewDevice = 'new_device';
    // A signed-in user confirms their phone by SMS (accounts that signed up by email).
    case VerifyPhone = 'verify_phone';
    // Adding or changing the bank account seller payouts go to (FIN04).
    case PayoutAccount = 'payout_account';
}
