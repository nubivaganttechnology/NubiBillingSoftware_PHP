<?php

$nonEmptyEnv = static function (string $key, mixed $fallback = null): mixed {
    $value = env($key);

    return ($value !== null && $value !== '') ? $value : $fallback;
};

$roleSmtpMailer = static function (string $prefix, string $defaultFromAddress) use ($nonEmptyEnv): array {
    $username = $nonEmptyEnv("{$prefix}_USERNAME", $nonEmptyEnv('MAIL_USERNAME'));
    $fallbackFrom = is_string($username) && filter_var($username, FILTER_VALIDATE_EMAIL) !== false
        ? $username
        : $nonEmptyEnv('MAIL_FROM_ADDRESS', $defaultFromAddress);

    return [
        'transport' => $nonEmptyEnv("{$prefix}_MAILER", $nonEmptyEnv('MAIL_MAILER', 'smtp')),
        'scheme' => $nonEmptyEnv("{$prefix}_SCHEME", env('MAIL_SCHEME')),
        'url' => $nonEmptyEnv("{$prefix}_URL", env('MAIL_URL')),
        'host' => $nonEmptyEnv("{$prefix}_HOST", $nonEmptyEnv('MAIL_HOST', '127.0.0.1')),
        'port' => (int) $nonEmptyEnv("{$prefix}_PORT", $nonEmptyEnv('MAIL_PORT', 587)),
        'encryption' => $nonEmptyEnv("{$prefix}_ENCRYPTION", $nonEmptyEnv('MAIL_ENCRYPTION', 'tls')),
        'username' => $username,
        'password' => $nonEmptyEnv("{$prefix}_PASSWORD", env('MAIL_PASSWORD')),
        'timeout' => (int) $nonEmptyEnv("{$prefix}_TIMEOUT", $nonEmptyEnv('MAIL_TIMEOUT', 30)),
        'local_domain' => $nonEmptyEnv('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        'from' => [
            'address' => $nonEmptyEnv("{$prefix}_FROM_ADDRESS", $fallbackFrom),
            'name' => $nonEmptyEnv("{$prefix}_FROM_NAME", $nonEmptyEnv('MAIL_FROM_NAME', env('APP_NAME', 'Laravel'))),
        ],
    ];
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => (int) env('MAIL_PORT', 587),
            'encryption' => env('MAIL_ENCRYPTION', 'tls'),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => (int) env('MAIL_TIMEOUT', 30),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        // Dedicated role-based SMTP mailers (e.g., MilesWeb mPanel mailboxes)
        'noreply' => $roleSmtpMailer('MAIL_NOREPLY', 'noreply@nubibillerp.nubivagant.in'),
        'info' => $roleSmtpMailer('MAIL_INFO', 'info@nubibillerp.nubivagant.in'),
        'support' => $roleSmtpMailer('MAIL_SUPPORT', 'support@nubibillerp.nubivagant.in'),

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Management, IMAP Sync & Delivery Monitoring
    |--------------------------------------------------------------------------
    |
    | Controlled via environment variables with safe rollout defaults.
    | Credentials are NEVER persisted in database tables or exposed in UI.
    |
    */
    'monitoring' => [
        'enabled' => filter_var(env('EMAIL_MONITORING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'sent_archive_enabled' => filter_var(env('EMAIL_SENT_ARCHIVE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'bounce_monitor_enabled' => filter_var(env('EMAIL_BOUNCE_MONITOR_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'auto_retry_enabled' => filter_var(env('EMAIL_AUTO_RETRY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'manual_retry_enabled' => filter_var(env('EMAIL_MANUAL_RETRY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'fcm_alerts_enabled' => filter_var(env('EMAIL_FCM_ALERTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        'message_id_domain' => $nonEmptyEnv(
            'EMAIL_MESSAGE_ID_DOMAIN',
            parse_url((string) env('APP_URL', ''), PHP_URL_HOST) ?: null
        ),
        'tracking_header' => 'X-NubiBill-Tracking-Id',

        'spool_disk' => $nonEmptyEnv('EMAIL_ARCHIVE_SPOOL_DISK', 'private'),
        'spool_directory' => 'email-archive',

        'imap' => [
            'driver' => strtolower((string) $nonEmptyEnv('EMAIL_IMAP_DRIVER', 'auto')),
            'connect_timeout_seconds' => max(3, (int) env('EMAIL_IMAP_CONNECT_TIMEOUT', 10)),
            'read_timeout_seconds' => max(5, (int) env('EMAIL_IMAP_READ_TIMEOUT', 15)),
            'verify_peer' => filter_var(env('EMAIL_IMAP_VERIFY_PEER', true), FILTER_VALIDATE_BOOLEAN),
            'verify_peer_name' => filter_var(env('EMAIL_IMAP_VERIFY_PEER_NAME', true), FILTER_VALIDATE_BOOLEAN),
            'ca_file' => $nonEmptyEnv('EMAIL_IMAP_CA_FILE'),
            'batch_size' => max(1, min(200, (int) env('EMAIL_IMAP_BATCH_SIZE', 50))),
            'max_bounce_bytes' => max(65536, (int) env('EMAIL_IMAP_MAX_BOUNCE_BYTES', 2 * 1024 * 1024)),
            'max_archive_bytes' => max(65536, (int) env('EMAIL_IMAP_MAX_ARCHIVE_BYTES', 10 * 1024 * 1024)),
            'sync_lock_seconds' => max(60, (int) env('EMAIL_IMAP_LOCK_SECONDS', 300)),
            // Comma-separated authserv-id hostnames written by YOUR trusted receiving MX (empty = fail closed / UNVERIFIED)
            'trusted_authserv_ids' => array_values(array_filter(array_map(
                static fn (string $host): string => strtolower(trim($host)),
                explode(',', (string) env('EMAIL_TRUSTED_AUTHSERV_IDS', ''))
            ), static fn (string $host): bool => $host !== '')),
        ],

        'retry' => [
            'max_attempts' => max(1, min(10, (int) env('EMAIL_RETRY_MAX_ATTEMPTS', 3))),
            'payload_ttl_hours' => max(1, (int) env('EMAIL_RETRY_PAYLOAD_TTL_HOURS', 72)),
            'backoff_minutes' => [5, 15, 60],
            'archive_max_attempts' => max(1, min(10, (int) env('EMAIL_ARCHIVE_MAX_ATTEMPTS', 5))),
            'archive_backoff_minutes' => [5, 15, 30, 60, 180],
        ],

        'retention' => [
            'spool_failed_days' => max(1, (int) env('EMAIL_RETENTION_SPOOL_FAILED_DAYS', 7)),
            'events_days' => max(7, (int) env('EMAIL_RETENTION_EVENTS_DAYS', 180)),
            'messages_days' => max(30, (int) env('EMAIL_RETENTION_MESSAGES_DAYS', 365)),
            'imap_cursor_days' => max(30, (int) env('EMAIL_RETENTION_IMAP_CURSOR_DAYS', 180)),
        ],

        'alerts' => [
            'hard_bounce_spike_threshold' => max(1, (int) env('EMAIL_ALERT_HARD_BOUNCE_THRESHOLD', 3)),
            'hard_bounce_window_minutes' => max(5, (int) env('EMAIL_ALERT_HARD_BOUNCE_WINDOW_MINUTES', 60)),
            'imap_failure_threshold' => max(1, (int) env('EMAIL_ALERT_IMAP_FAILURE_THRESHOLD', 3)),
            'dedupe_minutes' => max(5, (int) env('EMAIL_ALERT_DEDUPE_MINUTES', 60)),
            'critical_categories' => [
                'SUBSCRIPTION_BILL',
                'SUBSCRIPTION_LIFECYCLE',
                'ADMIN_ALERT_OWNER',
                'ADMIN_ALERT_COMPLAINT',
            ],
        ],

        'mailboxes' => [
            'info' => [
                'key' => 'info',
                'address' => $nonEmptyEnv('MAIL_INFO_FROM_ADDRESS', $nonEmptyEnv('MAIL_INFO_USERNAME')),
                'sent_archive_enabled' => true,
                'bounce_monitor_enabled' => true,
                'auto_retry_enabled' => false,
                'persist_body_enabled' => false,
                'imap_host' => $nonEmptyEnv('MAIL_INFO_IMAP_HOST', $nonEmptyEnv('MAIL_INFO_HOST')),
                'imap_port' => (int) $nonEmptyEnv('MAIL_INFO_IMAP_PORT', 993),
                'imap_encryption' => strtolower((string) $nonEmptyEnv('MAIL_INFO_IMAP_ENCRYPTION', 'ssl')),
                'imap_username' => $nonEmptyEnv('MAIL_INFO_IMAP_USERNAME', $nonEmptyEnv('MAIL_INFO_USERNAME')),
                'imap_password' => $nonEmptyEnv('MAIL_INFO_IMAP_PASSWORD', $nonEmptyEnv('MAIL_INFO_PASSWORD')),
                'inbox_folder' => $nonEmptyEnv('MAIL_INFO_IMAP_INBOX_FOLDER', 'INBOX'),
                'sent_folder' => $nonEmptyEnv('MAIL_INFO_IMAP_SENT_FOLDER', 'Sent'),
            ],
            'support' => [
                'key' => 'support',
                'address' => $nonEmptyEnv('MAIL_SUPPORT_FROM_ADDRESS', $nonEmptyEnv('MAIL_SUPPORT_USERNAME')),
                'sent_archive_enabled' => true,
                'bounce_monitor_enabled' => true,
                'auto_retry_enabled' => false,
                'persist_body_enabled' => false,
                'imap_host' => $nonEmptyEnv('MAIL_SUPPORT_IMAP_HOST', $nonEmptyEnv('MAIL_SUPPORT_HOST')),
                'imap_port' => (int) $nonEmptyEnv('MAIL_SUPPORT_IMAP_PORT', 993),
                'imap_encryption' => strtolower((string) $nonEmptyEnv('MAIL_SUPPORT_IMAP_ENCRYPTION', 'ssl')),
                'imap_username' => $nonEmptyEnv('MAIL_SUPPORT_IMAP_USERNAME', $nonEmptyEnv('MAIL_SUPPORT_USERNAME')),
                'imap_password' => $nonEmptyEnv('MAIL_SUPPORT_IMAP_PASSWORD', $nonEmptyEnv('MAIL_SUPPORT_PASSWORD')),
                'inbox_folder' => $nonEmptyEnv('MAIL_SUPPORT_IMAP_INBOX_FOLDER', 'INBOX'),
                'sent_folder' => $nonEmptyEnv('MAIL_SUPPORT_IMAP_SENT_FOLDER', 'Sent'),
            ],
            'noreply' => [
                'key' => 'noreply',
                'address' => $nonEmptyEnv('MAIL_NOREPLY_FROM_ADDRESS', $nonEmptyEnv('MAIL_NOREPLY_USERNAME')),
                'sent_archive_enabled' => false,
                'bounce_monitor_enabled' => true,
                'auto_retry_enabled' => false,
                'persist_body_enabled' => false,
                'imap_host' => $nonEmptyEnv('MAIL_NOREPLY_IMAP_HOST', $nonEmptyEnv('MAIL_NOREPLY_HOST')),
                'imap_port' => (int) $nonEmptyEnv('MAIL_NOREPLY_IMAP_PORT', 993),
                'imap_encryption' => strtolower((string) $nonEmptyEnv('MAIL_NOREPLY_IMAP_ENCRYPTION', 'ssl')),
                'imap_username' => $nonEmptyEnv('MAIL_NOREPLY_IMAP_USERNAME', $nonEmptyEnv('MAIL_NOREPLY_USERNAME')),
                'imap_password' => $nonEmptyEnv('MAIL_NOREPLY_IMAP_PASSWORD', $nonEmptyEnv('MAIL_NOREPLY_PASSWORD')),
                'inbox_folder' => $nonEmptyEnv('MAIL_NOREPLY_IMAP_INBOX_FOLDER', 'INBOX'),
                'sent_folder' => $nonEmptyEnv('MAIL_NOREPLY_IMAP_SENT_FOLDER', 'Sent'),
            ],
        ],
    ],

];
