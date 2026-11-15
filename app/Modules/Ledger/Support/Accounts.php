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

    /** WHY ME's earned revenue from Vendor Pro and Service Provider Pro subscriptions (MON01, FIN02). */
    public const SUBSCRIPTION_REVENUE = 'subscription_revenue';

    /** WHY ME's earned revenue from 7-day and 30-day featured listing placements (MON02, FIN02). */
    public const FEATURED_REVENUE = 'featured_revenue';

    /** WHY ME's earned revenue from paid standard and featured job posts (MON03, FIN02). */
    public const JOB_POST_REVENUE = 'job_post_revenue';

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
