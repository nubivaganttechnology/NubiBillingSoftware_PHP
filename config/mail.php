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
        'noreply' => $roleSmtpMailer('MAIL_NOREPLY', 'noreply@nubibilling.com'),
        'info' => $roleSmtpMailer('MAIL_INFO', 'info@nubibilling.com'),
        'support' => $roleSmtpMailer('MAIL_SUPPORT', 'support@nubibilling.com'),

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

];
