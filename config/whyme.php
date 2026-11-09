<?php

// WHY ME platform settings. Values that the owner must be able to change without
// a release live in the `settings` / `feature_flags` tables instead (MON06).

return [

    'otp' => [
        'ttl_seconds' => (int) env('OTP_TTL_SECONDS', 300),
        'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
        'resend_cooldown_seconds' => (int) env('OTP_RESEND_COOLDOWN_SECONDS', 60),
        // TEMPORARY, until Termii's sender ID is approved: a fixed code (e.g. 000000) that
        // sign-up and new-device sign-in accept in place of the SMS code. Empty = off.
        // Never accepted for password reset: it would let anyone take over any account
        // knowing only the phone number. Remove before launch (whyme:sms-check warns).
        'bypass_code' => env('OTP_BYPASS_CODE'),
    ],

    'sms' => [
        // log (local dev: the code is written to the log) | termii | array (tests)
        'driver' => env('SMS_DRIVER', 'log'),
        'termii' => [
            // Confirm the base URL and payload against Termii's current docs before going live.
            'base_url' => env('TERMII_BASE_URL', 'https://api.ng.termii.com'),
            'api_key' => env('TERMII_API_KEY'),
            'sender_id' => env('TERMII_SENDER_ID', 'WHYME'),
            'channel' => env('TERMII_CHANNEL', 'dnd'),
        ],
    ],

    'tokens' => [
        'expire_days' => (int) env('API_TOKEN_EXPIRE_DAYS', 30),
    ],

    'idempotency' => [
        'retention_days' => (int) env('IDEMPOTENCY_RETENTION_DAYS', 7),
        'lock_seconds' => 30,
    ],

    'search' => [
        // Must equal MySQL's innodb_ft_min_token_size. Production sets both to 2 so
        // "AC" and "TV" are indexed (docs/01 §10); shorter words fall back to REGEXP.
        'min_token_size' => (int) env('SEARCH_FT_MIN_TOKEN_SIZE', 3),
    ],

    // Defaults only; the `app.min_version.*` settings override them (docs/01 §5.6).
    'app_versions' => [
        'android' => env('MIN_APP_VERSION_ANDROID', '0.0.0'),
        'ios' => env('MIN_APP_VERSION_IOS', '0.0.0'),
    ],

    'payments' => [
        // Where Paystack sends buyers back to after paying: {web_url}/orders/{order id}.
        'web_url' => rtrim((string) env('WEB_URL', 'http://localhost:3000'), '/'),
        // Paystack needs an email for every payment. Buyers who signed up with a phone only
        // get {user id}@{this domain}; set it to a domain WHY ME owns before going live.
        'fallback_email_domain' => env('PAYMENT_FALLBACK_EMAIL_DOMAIN', 'example.com'),
        // Unpaid checkouts are re-checked with the gateway for this long (PAY07), then left alone.
        'reconcile_hours' => (int) env('PAYMENT_RECONCILE_HOURS', 48),
        'paystack' => [
            'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
            'secret_key' => env('PAYSTACK_SECRET_KEY'),
            'public_key' => env('PAYSTACK_PUBLIC_KEY'),
            // The whsec_ webhook signing secret (Paystack-Signature header), when the dashboard
            // has one. Without it, the older x-paystack-signature (signed with the secret key) is checked.
            'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
            'timeout_seconds' => 15,
            // Paystack's NGN transfer fees, which WHY ME pays (DEC09): [up to this amount, fee], in
            // kobo; null means "anything above". Only for showing an estimate before a payout: the
            // real fee comes back with the transfer.
            'transfer_fees_kobo' => [[500_000, 1_000], [5_000_000, 2_500], [null, 5_000]],
        ],
    ],

    'admin' => [
        // TOTP MFA for staff (NFR02). Off locally so the first login is quick; on in production.
        'mfa_required' => (bool) env('ADMIN_MFA_REQUIRED', env('APP_ENV') === 'production'),

        // First super-admin, created by `db:seed` (AdminSeeder). Remove from .env afterwards.
        'seed_email' => env('ADMIN_EMAIL'),
        'seed_password' => env('ADMIN_PASSWORD'),
    ],

];
