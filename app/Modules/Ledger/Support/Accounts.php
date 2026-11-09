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

    /** WHY ME's earned commission. Zero until the owner sets a rate (MON07, DEC09). */
    public const COMMISSION_REVENUE = 'commission_revenue';

    /** What the gateway charged to send payouts. */
    public const TRANSFER_FEES = 'transfer_fees';

    /** Released to a seller and owed to them until the transfer succeeds. */
    public static function vendorPayable(string $sellerId): string
    {
        return 'vendor_payable:'.$sellerId;
    }

    public static function gatewayBalance(string $gateway): string
    {
        return 'gateway_balance:'.$gateway;
    }

    /**
     * WHY ME's own money put into a gateway balance (a top-up), so the fees WHY ME pays
     * (DEC09) never come out of money held for buyers or owed to sellers.
     */
    public static function platformFunding(string $gateway): string
    {
        return 'platform_funding:'.$gateway;
    }
}
