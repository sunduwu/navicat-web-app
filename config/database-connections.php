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

    /*
    | SQL editor (Phase 4). One run executes a script statement by statement on one
    | connection. Rows are capped per statement (the user's limit, at most hard_max_rows)
    | and across the whole run (max_total_rows), so a script cannot exhaust PHP memory.
    */
    'editor' => [
        'max_script_bytes' => (int) env('DB_CONNECTIONS_EDITOR_MAX_SCRIPT_BYTES', 1048576),
        'max_statements' => (int) env('DB_CONNECTIONS_EDITOR_MAX_STATEMENTS', 500),
        'max_result_sets' => (int) env('DB_CONNECTIONS_EDITOR_MAX_RESULT_SETS', 20),
        'max_total_rows' => (int) env('DB_CONNECTIONS_EDITOR_MAX_TOTAL_ROWS', 100000),
        'runs_per_minute' => (int) env('DB_CONNECTIONS_EDITOR_RUNS', 60),
        // Newest entries kept per user; the SQL stored per entry is cut at history_sql_bytes.
        'history_limit' => (int) env('DB_CONNECTIONS_EDITOR_HISTORY_LIMIT', 1000),
        'history_sql_bytes' => (int) env('DB_CONNECTIONS_EDITOR_HISTORY_SQL_BYTES', 65536),
        'saved_queries_limit' => (int) env('DB_CONNECTIONS_EDITOR_SAVED_LIMIT', 500),
    ],

    // Table data viewer (Phase 5): rows per page, edits applied at once, filter size.
    'data' => [
        'default_page_size' => (int) env('DB_CONNECTIONS_DATA_PAGE_SIZE', 500),
        'max_page_size' => (int) env('DB_CONNECTIONS_DATA_MAX_PAGE_SIZE', 5000),
        'max_changes' => (int) env('DB_CONNECTIONS_DATA_MAX_CHANGES', 1000),
        'max_filter_conditions' => (int) env('DB_CONNECTIONS_DATA_MAX_FILTER_CONDITIONS', 20),
        'requests_per_minute' => (int) env('DB_CONNECTIONS_DATA_REQUESTS', 120),
    ],

    // Table designer (Phase 6A): size limits of one save, and the request rate.
    'schema' => [
        'max_columns' => (int) env('DB_CONNECTIONS_SCHEMA_MAX_COLUMNS', 1000),
        'max_indexes' => (int) env('DB_CONNECTIONS_SCHEMA_MAX_INDEXES', 256),
        'max_foreign_keys' => (int) env('DB_CONNECTIONS_SCHEMA_MAX_FOREIGN_KEYS', 256),
        // Object editor: the longest CREATE statement accepted for a view, routine or trigger.
        'max_statement_bytes' => (int) env('DB_CONNECTIONS_SCHEMA_MAX_STATEMENT_BYTES', 262144),
        'requests_per_minute' => (int) env('DB_CONNECTIONS_SCHEMA_REQUESTS', 60),
    ],

    // Background exports (Phase 7A): per user, per file, and how long files are kept.
    'exports' => [
        'max_pending' => (int) env('DB_CONNECTIONS_EXPORT_MAX_PENDING', 3),
        'max_tables' => (int) env('DB_CONNECTIONS_EXPORT_MAX_TABLES', 200),
        'max_selected_rows' => (int) env('DB_CONNECTIONS_EXPORT_MAX_SELECTED_ROWS', 5000),
        'max_file_bytes' => (int) env('DB_CONNECTIONS_EXPORT_MAX_FILE_BYTES', 2147483648),
        // An export stops before the disk has less than this left.
        'min_free_bytes' => (int) env('DB_CONNECTIONS_EXPORT_MIN_FREE_BYTES', 524288000),
        'timeout_seconds' => (int) env('DB_CONNECTIONS_EXPORT_TIMEOUT', 3600),
        'retention_hours' => (int) env('DB_CONNECTIONS_EXPORT_RETENTION_HOURS', 24),
        'requests_per_minute' => (int) env('DB_CONNECTIONS_EXPORT_REQUESTS', 20),
    ],

    // Imports (Phase 7B): per user, per file, and how long files are kept.
    'imports' => [
        'max_pending' => (int) env('DB_CONNECTIONS_IMPORT_MAX_PENDING', 3),
        'max_file_bytes' => (int) env('DB_CONNECTIONS_IMPORT_MAX_FILE_BYTES', 1073741824),
        // The browser sends files in pieces of this size: keep it under post_max_size.
        'max_piece_bytes' => (int) env('DB_CONNECTIONS_IMPORT_MAX_PIECE_BYTES', 4194304),
        'min_free_bytes' => (int) env('DB_CONNECTIONS_IMPORT_MIN_FREE_BYTES', 524288000),
        'timeout_seconds' => (int) env('DB_CONNECTIONS_IMPORT_TIMEOUT', 3600),
        'retention_hours' => (int) env('DB_CONNECTIONS_IMPORT_RETENTION_HOURS', 24),
        'requests_per_minute' => (int) env('DB_CONNECTIONS_IMPORT_REQUESTS', 20),
        'pieces_per_minute' => (int) env('DB_CONNECTIONS_IMPORT_PIECES', 600),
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

        // When non-empty, ONLY these ports may be used (e.g. "3306,5432"); limits the
        // app's use as a port scanner. Empty = any port 1-65535.
        'allowed_ports' => array_values(array_map('intval', array_filter(explode(',', (string) env('DB_CONNECTIONS_ALLOWED_PORTS', ''))))),
    ],

    /*
    | SSH tunnels (Phase 8B). The app starts the OpenSSH client with an argument list
    | (never a shell); the path must be absolute and name ssh (ssh.exe). The SSH
    | host is checked by the network rules above; the database behind the tunnel is
    | reached from the SSH server, in its network.
    */
    'ssh' => [
        'enabled' => (bool) env('DB_CONNECTIONS_SSH_ENABLED', true),
        'binary' => (string) env('DB_CONNECTIONS_SSH_BINARY', PHP_OS_FAMILY === 'Windows' ? 'C:\\Windows\\System32\\OpenSSH\\ssh.exe' : '/usr/bin/ssh'),
        // Ports SSH may use. Empty = 22 plus DB_CONNECTIONS_ALLOWED_PORTS.
        'allowed_ports' => array_values(array_map('intval', array_filter(explode(',', (string) env('DB_CONNECTIONS_SSH_ALLOWED_PORTS', ''))))),
        // How long a tunnel may take to come up (handshake and authentication).
        'start_timeout_seconds' => (int) env('DB_CONNECTIONS_SSH_START_TIMEOUT', 15),
        // The PHP CLI that runs the askpass helper. Empty = this PHP, or the php beside it.
        'php_binary' => (string) env('DB_CONNECTIONS_SSH_PHP', ''),
    ],

    /*
    | SQLite files are opened from the server's filesystem, so only files inside these
    | directories may be used. The application's own database is always refused.
    | Profiles store a path RELATIVE to the first directory, so server paths are never
    | typed by, or shown to, users.
    */
    'sqlite' => [
        'allowed_paths' => array_values(array_filter(explode(',', (string) env('DB_CONNECTIONS_SQLITE_PATHS', storage_path('app/sqlite'))))),
    ],

    /*
    | Credentials of saved connections are encrypted with this key (AES-256-GCM).
    | Defaults to APP_KEY. Set a dedicated key to decouple it from APP_KEY; list old
    | keys in DB_CREDENTIALS_PREVIOUS_KEYS while rotating.
    */
    'credentials' => [
        'key' => env('DB_CREDENTIALS_KEY') ?: env('APP_KEY'),
        'previous_keys' => array_values(array_filter(explode(',', (string) env('DB_CREDENTIALS_PREVIOUS_KEYS', '')))),
    ],

    /*
    | A "connected" profile stays connected for this many minutes without activity.
    | PHP opens database connections per request; this is the user-facing session state.
    */
    'session_idle_minutes' => (int) env('DB_CONNECTIONS_SESSION_IDLE_MINUTES', 60),

    /*
    | Explorer metadata (databases, schemas, objects, table structure) is cached per
    | user and connection for this many seconds; 0 disables caching. Refreshing a node
    | in the explorer bypasses the cache, and (re)connecting clears it.
    */
    'metadata_cache_seconds' => (int) env('DB_CONNECTIONS_METADATA_CACHE_SECONDS', 300),

    // Per-user rate limit for explorer metadata requests.
    'metadata_requests_per_minute' => (int) env('DB_CONNECTIONS_METADATA_REQUESTS', 240),

    // Per-user rate limit for database-wide object searches (each may read many schemas).
    'metadata_searches_per_minute' => (int) env('DB_CONNECTIONS_METADATA_SEARCHES', 30),

    // Per-user rate limit for test/connect requests (each one opens a network connection).
    'connect_attempts_per_minute' => (int) env('DB_CONNECTIONS_CONNECT_ATTEMPTS', 20),

];
