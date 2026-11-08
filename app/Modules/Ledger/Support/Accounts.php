<?php

namespace App\Modules\Ledger\Support;

/**
 * Ledger account names (docs/01 §8.5). Each gateway has its own balance account,
 * so what every gateway holds is known and reconciled separately.
 */
final class Accounts
{
    /** Money the platform holds for buyers until release or refund. Never revenue (AT48). */
    public const CUSTOMER_FUNDS_HELD = 'customer_funds_held';

    public const PROCESSING_FEES = 'processing_fees';

    public static function gatewayBalance(string $gateway): string
    {
        return 'gateway_balance:'.$gateway;
    }
}
