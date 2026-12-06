<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| User-managed database connections
|--------------------------------------------------------------------------
|
| Limits and network policy applied by DatabaseConnectionManager to every
| connection users open. This is unrelated to config/database.php, which
| configures the application's own database.
|
*/

$production = env('APP_ENV') === 'production';

return [

    'timeouts' => [
        'connect_default' => (int) env('DB_CONNECTIONS_CONNECT_TIMEOUT', 10),
        'connect_max' => (int) env('DB_CONNECTIONS_CONNECT_TIMEOUT_MAX', 60),
        'query_default' => (int) env('DB_CONNECTIONS_QUERY_TIMEOUT', 30),
        'query_max' => (int) env('DB_CONNECTIONS_QUERY_TIMEOUT_MAX', 600),
    ],

    'results' => [
        'default_max_rows' => (int) env('DB_CONNECTIONS_DEFAULT_MAX_ROWS', 1000),
        'hard_max_rows' => (int) env('DB_CONNECTIONS_HARD_MAX_ROWS', 50000),
    ],

    // A reused connection idle for longer than this is pinged before use and reopened if dead.
    'ping_after_idle_seconds' => (int) env('DB_CONNECTIONS_PING_AFTER_IDLE', 30),

    /*
    | SSRF protection (CLAUDE.md §13.6–7). Link-local addresses (incl. cloud metadata
    | endpoints such as 169.254.169.254), "this network", multicast and broadcast
    | ranges are ALWAYS blocked and cannot be re-enabled here.
    */
    'network' => [
        // Loopback (127.0.0.0/8, ::1) reaches services on the app server itself.
        'allow_loopback' => (bool) env('DB_CONNECTIONS_ALLOW_LOOPBACK', ! $production),

        // RFC 1918 / ULA ranges — where most company databases live.
        'allow_private' => (bool) env('DB_CONNECTIONS_ALLOW_PRIVATE', true),

        // When non-empty, ONLY these CIDRs are reachable (enterprise allow-list).
        'allowed_cidrs' => array_values(array_filter(explode(',', (string) env('DB_CONNECTIONS_ALLOWED_CIDRS', '')))),

        // Additional CIDRs to block (e.g. the app's own infrastructure subnet).
        'blocked_cidrs' => array_values(array_filter(explode(',', (string) env('DB_CONNECTIONS_BLOCKED_CIDRS', '')))),
    ],

    /*
    | SQLite files are opened from the server's filesystem, so only files inside these
    | directories may be used. The application's own database is always refused.
    */
    'sqlite' => [
        'allowed_paths' => array_values(array_filter(explode(',', (string) env('DB_CONNECTIONS_SQLITE_PATHS', storage_path('app/sqlite'))))),
    ],

];
