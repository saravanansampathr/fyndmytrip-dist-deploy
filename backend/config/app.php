<?php

return [
    'name' => env('APP_NAME', 'FyndMyTrip'),
    'env' => env('APP_ENV', 'production'),
    // Never on the live API (its error pages would show keys and passwords),
    // even if APP_DEBUG=true is left in the live .env by mistake.
    'debug' => (bool) env('APP_DEBUG', false) && ! in_array(
        strtolower((string) parse_url((string) env('APP_URL', ''), PHP_URL_HOST)),
        array_map('strtolower', array_map('trim', explode(',', (string) env('SECURITY_LIVE_API_HOSTS', 'api.fyndmytrip.com')))),
        true,
    ),
    'url' => env('APP_URL', 'http://localhost'),

    // The customer website, used for links in emails (My Trips).
    'frontend_url' => env('FRONTEND_URL', 'https://fyndmytrip.com'),
    'timezone' => env('APP_TIMEZONE', 'Asia/Kolkata'),
    'locale' => env('APP_LOCALE', 'en'),
    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),
    'faker_locale' => env('APP_FAKER_LOCALE', 'en_IN'),
    'cipher' => 'AES-256-CBC',
    'key' => env('APP_KEY'),
    'previous_keys' => [
        ...array_filter(explode(',', env('APP_PREVIOUS_KEYS', ''))),
    ],
    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],
];
