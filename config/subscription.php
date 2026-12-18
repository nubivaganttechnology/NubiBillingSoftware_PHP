<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Offline Verification Window (D3)
    |--------------------------------------------------------------------------
    |
    | Maximum duration (in seconds) an offline client may rely on its last
    | verified signed license before requiring online server re-verification.
    | Default approved policy: 72 hours (259200 seconds).
    */
    'offline_verification_ttl_seconds' => env('SUBSCRIPTION_OFFLINE_VERIFICATION_TTL_SECONDS', 259200),

    'offline_verification_ttl_min_seconds' => 60,

    'offline_verification_ttl_max_seconds' => 259200,

    /*
    |--------------------------------------------------------------------------
    | Revoked Signing Key Policy
    |--------------------------------------------------------------------------
    |
    | Defines how licenses signed by a REVOKED signing key are handled during
    | verification. 'INVALIDATE' fails closed for any token signed by a revoked key.
    */
    'revoked_signing_key_policy' => 'INVALIDATE',

    /*
    |--------------------------------------------------------------------------
    | Ed25519 Signing Key Material (Server-Side Secret Configuration Only)
    |--------------------------------------------------------------------------
    |
    | Private keys must NEVER be stored in MySQL, SQLite, or Flutter client builds.
    | Set SUBSCRIPTION_ED25519_ACTIVE_KEY_ID and SUBSCRIPTION_ED25519_PRIVATE_KEY
    | (base64-encoded 64-byte libsodium Ed25519 secret key) in secure server env.
    */
    'signing' => [
        'active_key_id' => env('SUBSCRIPTION_ED25519_ACTIVE_KEY_ID'),
        'active_private_key' => env('SUBSCRIPTION_ED25519_PRIVATE_KEY'),
        'private_keys' => env('SUBSCRIPTION_ED25519_PRIVATE_KEYS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment Gateways (Paytm Primary, Razorpay Fallback)
    |--------------------------------------------------------------------------
    |
    | Runtime enable/disable toggles in payment_gateway_configs supersede the
    | default enabled booleans below. Merchant secrets must live only in env.
    */
    'gateways' => [
        'paytm' => [
            'provider' => 'PAYTM',
            'display_name' => 'Paytm',
            'enabled' => filter_var(env('SUBSCRIPTION_PAYTM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'sandbox_verified' => filter_var(env('SUBSCRIPTION_PAYTM_SANDBOX_VERIFIED', false), FILTER_VALIDATE_BOOLEAN),
            'priority' => 1,
            'mode' => strtoupper((string) env('SUBSCRIPTION_PAYTM_MODE', 'SANDBOX')),
            'merchant_id' => env('PAYTM_MERCHANT_ID'),
            'merchant_key' => env('PAYTM_MERCHANT_KEY'),
            'webhook_secret' => env('PAYTM_WEBHOOK_SECRET'),
            'website' => env('PAYTM_WEBSITE', 'WEBSTAGING'),
            'channel_id' => env('PAYTM_CHANNEL_ID', 'WEB'),
            'callback_url' => env('PAYTM_CALLBACK_URL'),
            'base_url' => env('PAYTM_BASE_URL'),
            'sandbox_base_url' => env('PAYTM_SANDBOX_BASE_URL', 'https://securestage.paytmpayments.com'),
            'production_base_url' => env('PAYTM_PRODUCTION_BASE_URL', 'https://secure.paytmpayments.com'),
            'timeout_seconds' => (int) env('PAYTM_TIMEOUT_SECONDS', 10),
        ],
        'razorpay' => [
            'provider' => 'RAZORPAY',
            'display_name' => 'Razorpay',
            'enabled' => filter_var(env('SUBSCRIPTION_RAZORPAY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'priority' => 2,
            'mode' => strtoupper((string) env('SUBSCRIPTION_RAZORPAY_MODE', 'SANDBOX')),
            'key_id' => env('RAZORPAY_KEY_ID'),
            'key_secret' => env('RAZORPAY_KEY_SECRET'),
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
            'base_url' => env('RAZORPAY_BASE_URL', 'https://api.razorpay.com/v1'),
            'timeout_seconds' => (int) env('RAZORPAY_TIMEOUT_SECONDS', 10),
        ],
    ],
];
