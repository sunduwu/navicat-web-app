<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Content Security Policy
    |--------------------------------------------------------------------------
    |
    | Enabled by default in production. In local development the Vite dev
    | server is served from a different origin with HMR websockets, so the
    | strict policy is off unless explicitly enabled.
    |
    */

    'csp' => [
        'enabled' => (bool) env('SECURITY_CSP_ENABLED', env('APP_ENV') === 'production'),
    ],

    'hsts' => [
        'enabled' => (bool) env('SECURITY_HSTS_ENABLED', env('APP_ENV') === 'production'),
        'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTPS enforcement
    |--------------------------------------------------------------------------
    |
    | When true, generated URLs use https:// (place TLS termination in front).
    |
    */

    'force_https' => (bool) env('SECURITY_FORCE_HTTPS', env('APP_ENV') === 'production'),

];
