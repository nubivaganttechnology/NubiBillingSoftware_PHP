<?php

$defaultOrigins = array_filter([
    rtrim((string) env('APP_URL', ''), '/'),
    'http://localhost:3000',
    'http://127.0.0.1:3000',
    'http://localhost:8000',
    'http://127.0.0.1:8000',
]);

$configuredOrigins = env('CORS_ALLOWED_ORIGINS');

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie', 'super-admin/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $configuredOrigins !== null && trim((string) $configuredOrigins) !== ''
        ? array_values(array_filter(array_map('trim', explode(',', (string) $configuredOrigins))))
        : array_values(array_unique($defaultOrigins)),

    'allowed_origins_patterns' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGIN_PATTERNS', ''))
    ))),

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        'X-Business-Id',
        'X-Outlet-Id',
        'Idempotency-Key',
        'X-Turnstile-Token',
    ],

    'exposed_headers' => [
        'X-RateLimit-Limit',
        'X-RateLimit-Remaining',
        'Retry-After',
        'X-Checksum-SHA256',
        'X-App-Version',
    ],

    'max_age' => 3600,

    'supports_credentials' => filter_var(env('CORS_SUPPORTS_CREDENTIALS', false), FILTER_VALIDATE_BOOLEAN),
];
