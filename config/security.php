<?php

return [
    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', ''))
    ), static fn (string $value): bool => $value !== '')),

    'blocked_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SECURITY_BLOCKED_IPS', ''))
    ))),

    'rate_limits' => [
        'api_per_minute' => (int) env('RATE_LIMIT_API_PER_MINUTE', 120),
        'sync_per_minute' => (int) env('RATE_LIMIT_SYNC_PER_MINUTE', 600),
        'login_per_minute' => (int) env('RATE_LIMIT_LOGIN_PER_MINUTE', 10),
        'login_ip_per_minute' => (int) env('RATE_LIMIT_LOGIN_IP_PER_MINUTE', 30),
        'register_per_minute' => (int) env('RATE_LIMIT_REGISTER_PER_MINUTE', 5),
        'register_per_hour' => (int) env('RATE_LIMIT_REGISTER_PER_HOUR', 20),
        'otp_send_per_minute' => (int) env('RATE_LIMIT_OTP_SEND_PER_MINUTE', 5),
        'otp_verify_per_minute' => (int) env('RATE_LIMIT_OTP_VERIFY_PER_MINUTE', 10),
        'ota_check_per_minute' => (int) env('RATE_LIMIT_OTA_CHECK_PER_MINUTE', 60),
        'ota_download_per_minute' => (int) env('RATE_LIMIT_OTA_DOWNLOAD_PER_MINUTE', 15),
        'ota_download_per_hour' => (int) env('RATE_LIMIT_OTA_DOWNLOAD_PER_HOUR', 60),
        'webhooks_per_minute' => (int) env('RATE_LIMIT_WEBHOOKS_PER_MINUTE', 120),
        'telemetry_chunk_per_minute' => (int) env('RATE_LIMIT_TELEMETRY_CHUNK_PER_MINUTE', 120),
        'web_public_per_minute' => (int) env('RATE_LIMIT_WEB_PUBLIC_PER_MINUTE', 60),
    ],

    'request_guards' => [
        'max_json_body_bytes' => (int) env('SECURITY_MAX_JSON_BODY_BYTES', 10 * 1024 * 1024),
        'max_default_body_bytes' => (int) env('SECURITY_MAX_BODY_BYTES', 25 * 1024 * 1024),
        'max_large_upload_bytes' => (int) env('SECURITY_MAX_LARGE_UPLOAD_BYTES', 512 * 1024 * 1024),
        'max_uri_length' => (int) env('SECURITY_MAX_URI_LENGTH', 2048),
    ],

    'auth' => [
        'lockout_max_attempts' => (int) env('AUTH_LOCKOUT_MAX_ATTEMPTS', 5),
        'lockout_decay_seconds' => (int) env('AUTH_LOCKOUT_DECAY_SECONDS', 900),
        'prevent_user_enumeration' => filter_var(env('SECURITY_PREVENT_USER_ENUMERATION', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'password' => [
        'driver' => (string) env('AUTH_PASSWORD_DRIVER', env('HASH_DRIVER', 'bcrypt')),
        'pepper' => (string) env('AUTH_PASSWORD_PEPPER', ''),
        'previous_peppers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AUTH_PASSWORD_PEPPER_PREVIOUS', ''))
        ), static fn (string $value): bool => $value !== '')),
        'allow_legacy_unpeppered_fallback' => filter_var(
            env('AUTH_PASSWORD_ALLOW_LEGACY_FALLBACK', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'require_pepper_in_production' => filter_var(
            env('AUTH_PASSWORD_REQUIRE_PEPPER_IN_PRODUCTION', true),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    'turnstile' => [
        'enabled' => filter_var(env('TURNSTILE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'secret_key' => (string) env('TURNSTILE_SECRET_KEY', ''),
        'verify_url' => (string) env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
        'timeout_seconds' => (int) env('TURNSTILE_TIMEOUT_SECONDS', 5),
    ],

    'notifications' => [
        'superuser_registration_alert_enabled' => filter_var(
            env('SUPERUSER_REGISTRATION_ALERT_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'superuser_complaint_alert_enabled' => filter_var(
            env('SUPERUSER_COMPLAINT_ALERT_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'superuser_error_alert_enabled' => filter_var(
            env('SUPERUSER_ERROR_ALERT_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'superuser_alert_emails' => array_values(array_filter(array_map(
            static fn (string $email): string => strtolower(trim($email)),
            explode(',', (string) env('SUPERUSER_ALERT_EMAILS', ''))
        ), static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)),
        'support_alert_email' => (static function (): string {
            foreach ([
                env('SUPERUSER_SUPPORT_ALERT_EMAIL'),
                env('MAIL_SUPPORT_FROM_ADDRESS'),
                env('MAIL_SUPPORT_USERNAME'),
                'support@nubibillerp.nubivagant.in',
            ] as $candidate) {
                $email = strtolower(trim((string) $candidate));
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    return $email;
                }
            }

            return 'support@nubibillerp.nubivagant.in';
        })(),
    ],

    'headers' => [
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
        'csp_api' => (string) env('SECURITY_CSP_API', "default-src 'none'; frame-ancestors 'none'"),
        'csp_web' => (string) env(
            'SECURITY_CSP_WEB',
            "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'self'"
        ),
        'csp_checkout' => (string) env(
            'SECURITY_CSP_CHECKOUT',
            "default-src 'self'; script-src 'self' 'unsafe-inline' https://checkout.razorpay.com; style-src 'self' 'unsafe-inline'; frame-src https://api.razorpay.com https://checkout.razorpay.com; connect-src 'self' https://api.razorpay.com https://lumberjack.razorpay.com; img-src 'self' data: https:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'"
        ),
    ],
];
