# Phase 2 — Database Connectivity

This document covers the connectivity layer: drivers, saved connection profiles, the connection API, security controls, how it is tested, and its known limitations.

## Architecture

```
HTTP (session + CSRF)
  └─ Api\ConnectionProfileController / Api\ConnectionSessionController   thin: validate → authorize → service
       ├─ Requests\Connections\*                       1st validation layer (format, enum, engine availability)
       ├─ Policies\ConnectionProfilePolicy             ownership + permission
       └─ Services\Database\ConnectionProfileService   use cases: CRUD, test, connect, disconnect, reconnect, duplicate
            ├─ ConnectionConfigFactory                  profile / form input → decrypted ConnectionConfig
            ├─ DatabaseConnectionRegistry               per-user "connected" state (cache), bound to a settings hash
            ├─ AuditLogger                              "audit" log channel, ids only
            └─ DatabaseConnectionManager (scoped)       the ONLY way to open a user connection
                 ├─ DatabaseDriverFactory (DriverRegistry)   engine → driver class (config/database-drivers.php)
                 ├─ ExtensionInspector                         refuses engines whose PHP extension is not loaded
                 ├─ ConnectionPolicy                           SSRF / port / SQLite path rules, DNS resolved once
                 ├─ ErrorMessageSanitizer                      strips credentials/hosts from driver messages
                 └─ DatabaseDriverInterface
                      └─ Drivers\Pdo\AbstractPdoDriver   PDO plumbing, row caps, value conversion, error mapping
                           ├─ MySQL\MySqlDriver → MariaDB\MariaDbDriver
                           ├─ PostgreSQL\PostgreSqlDriver
                           └─ SQLite\SqliteDriver

DatabaseMetadataService   databases / schemas / tables / columns / indexes / foreign keys of a CONNECTED profile
                          (service only; the explorer endpoints that expose it are Phase 3)
```

Key points:

- **Per request.** PHP cannot keep a connection across HTTP requests. "Connected" means the server verified the connection and the user has not disconnected, edited the connection settings, logged out, or been idle longer than `DB_CONNECTIONS_SESSION_IDLE_MINUTES`. Each later request reopens the connection lazily through the manager, which is scoped per request and disconnects everything when the request (or queue job) ends.
- **No shared handles.** Persistent PDO connections are never used, so a connection cannot leak from one user or profile to another. Connections are keyed by profile id, database and a keyed hash of the settings.
- **Driver isolation.** Engine-specific SQL, DSNs, timeouts, read-only enforcement and error codes live only in the driver. Adding an engine means one driver class, one line in `config/database-drivers.php` and its integration test class.

## Drivers

| Engine     | Driver class                       | PHP extension | Verified against (this environment)         |
|------------|------------------------------------|---------------|----------------------------------------------|
| MySQL      | `App\Drivers\MySQL\MySqlDriver`    | `pdo_mysql`   | MariaDB 10.1.21 only. **Not verified on Oracle MySQL 8.** |
| MariaDB    | `App\Drivers\MariaDB\MariaDbDriver`| `pdo_mysql`   | MariaDB 10.4.32                              |
| PostgreSQL | `App\Drivers\PostgreSQL\PostgreSqlDriver` | `pdo_pgsql` | PostgreSQL 18 is installed, but the tests skip until `DB_IT_PGSQL_*` credentials are set |
| SQLite     | `App\Drivers\SQLite\SqliteDriver`  | `pdo_sqlite`  | SQLite (bundled with PHP 8.2)                |

Engine notes:

- **MySQL / MariaDB**
  - Unbuffered result sets: rows are streamed and reading stops at `maxRows + 1`.
  - Multi-statements and `LOAD DATA LOCAL` are disabled.
  - Statement timeout: MariaDB uses `max_statement_time`, MySQL ≥ 5.7.8 uses `max_execution_time` (SELECT only).
  - Read-only mode uses `SET SESSION TRANSACTION READ ONLY`, which also blocks DDL.
- **PostgreSQL**
  - Each statement runs in a transaction with `SET LOCAL statement_timeout`.
  - Results stream through a server-side cursor (`FETCH FORWARD maxRows+1`). Without it, `pdo_pgsql` would buffer the whole result.
  - Statements that cannot run in a transaction (e.g. `CREATE INDEX CONCURRENTLY`) are retried outside it.
  - Read-only mode uses `SET TRANSACTION READ ONLY` and rolls back.
  - A connection is bound to one database. Metadata for another database needs a connection to that database.
  - Before libpq connects, the driver checks that the (policy-validated) address answers on the port within the connect timeout. The libpq 11 bundled with the Windows PHP builds ignores `connect_timeout` and would otherwise wait for the OS TCP timeout (~21 s).
- **SQLite**
  - The file must already exist (it is opened without `SQLITE_OPEN_CREATE`) and must be inside `DB_CONNECTIONS_SQLITE_PATHS`.
  - The application's own database is always refused.
  - Read-only mode uses `PRAGMA query_only`.
  - `ATTACH DATABASE` and `VACUUM … INTO` are refused (`SqliteStatementGuard`): they would open or write files outside the allowed directories, e.g. the application database or a file under the web root. Statement batches are refused too, because PDO would otherwise run only the first statement without an error. `load_extension()` is disabled by PDO.
  - **No statement timeout:** SQLite has none that PDO can reach. The query timeout is applied as the busy (lock-wait) timeout.

## PHP extension requirements

| Environment | Required |
|-------------|----------|
| All         | `pdo`, `pdo_sqlite` (application DB in development, SQLite connections) |
| MySQL / MariaDB connections | `pdo_mysql` |
| PostgreSQL connections | `pdo_pgsql` |

An engine is offered only when **both** its driver is registered **and** its extension is loaded (`EngineCatalog`, `ExtensionInspector`). The API validation, the connection manager and the UI all refuse it otherwise, with the missing extension named. This is tested both with a simulated missing extension and with the real runtime: running PHPUnit without `pdo_pgsql` skips the PostgreSQL tests, with that reason.

Local XAMPP: `pdo_pgsql` is commented out in `C:\xampp8\php\php.ini`. It is loaded per process instead of editing php.ini:

- Tests: `composer test:all` / `composer test:integration` (they pass `-d extension=pdo_pgsql`).
- Dev server with PostgreSQL support: the `dbstudio-pgsql` entry in `.claude/launch.json` (`php -d extension=pdo_pgsql -S 127.0.0.1:8001 -t public .claude/dev-server-router.php`).
- Production: enable the extensions in the PHP-FPM image (`docker-php-ext-install pdo_mysql pdo_pgsql`).

## API

All endpoints:

- Use session authentication (web middleware group: cookie, CSRF, `auth`, `auth.session`, `active`).
- Return JSON.
- Only resolve connection profiles owned by the current user. Other ids return **404**, including for super administrators.

| Method | Path | Permission | Description |
|--------|------|-----------|-------------|
| GET    | `/api/connections` | `structure.view` | List the user's profiles |
| POST   | `/api/connections` | `connections.manage` | Create (201) |
| GET    | `/api/connections/{id}` | `structure.view` | Show |
| PUT    | `/api/connections/{id}` | `connections.manage` | Replace settings. A blank `password` keeps the saved one; `clear_password: true` removes it. Changing connection settings disconnects the profile |
| DELETE | `/api/connections/{id}` | `connections.manage` | Delete (204). Also disconnects |
| POST   | `/api/connections/{id}/duplicate` | `connections.manage` | Copy, named "Name (copy)" (201) |
| POST   | `/api/connections/{id}/test` | `structure.view` | Test on a throw-away connection → `{data: TestResult}` |
| POST   | `/api/connections/test` | `connections.manage` | Test unsaved settings. `connection_id` (optional, owned) supplies the saved password when the field is blank |
| POST   | `/api/connections/{id}/connect` | `structure.view` | Open and verify the connection → profile with `state.status = "connected"` |
| POST   | `/api/connections/{id}/reconnect` | `structure.view` | Disconnect, then connect |
| POST   | `/api/connections/{id}/disconnect` | `structure.view` | Close the connection → `state.status = "disconnected"` |

Request body (create, update, test):

```json
{
  "name": "Production MySQL", "color": "#1f6feb", "folder": "Production",
  "type": "mysql|mariadb|pgsql|sqlite",
  "host": "db.internal", "port": 3306, "username": "app", "password": "…", "database": "shop",
  "file_path": "reports/app.sqlite",
  "ssl_mode": "disable|prefer|require",
  "connect_timeout": 10, "query_timeout": 30
}
```

Field rules:

- `name`, `color` and `folder` apply to create and update only.
- Network engines take `host`, `port`, `username`, `password` and `database`. SQLite takes only `file_path`, relative to the first SQLite directory. Fields that don't apply to the engine are rejected.
- `require` is accepted for PostgreSQL only. Certificate verification is Phase 8.

Profile response (the only shape a profile leaves the server in; it never includes the password or its ciphertext):

```json
{ "data": {
  "id": 1, "name": "…", "color": "#1f6feb", "folder": "…", "type": "mariadb", "engineLabel": "MariaDB",
  "host": "…", "port": 3307, "effectivePort": 3307, "username": "…", "database": null, "filePath": null,
  "sslMode": "prefer", "connectTimeout": 10, "queryTimeout": 30, "hasPassword": true,
  "state": { "status": "connected", "connectedAt": "…", "lastActivityAt": "…", "serverVersion": "10.4.32-MariaDB", "encrypted": false },
  "lastError": null, "serverVersion": "…", "lastConnectedAt": "…", "lastTestedAt": "…", "createdAt": "…", "updatedAt": "…"
} }
```

Test result: `{ "data": { "success": false, "message": "Access denied for user …", "errorCode": "authentication_failed", "serverVersion": null, "latencyMs": null, "encrypted": false } }`. A failed test is a normal outcome and returns HTTP 200.

Errors: `{ "error": { "code": "…", "message": "…" } }`

| code | HTTP |
|------|------|
| `authentication_failed`, `connection_not_allowed`, `unsupported`, `query_failed`, `query_timeout` | 422 |
| `connection_failed` | 502 |
| `connection_timeout` | 504 |
| `driver_unavailable` | 503 |
| `not_connected` | 409 |
| `unauthenticated` | 401 |
| `forbidden` | 403 |
| `not_found` | 404 |
| `csrf_mismatch` | 419 |
| `too_many_requests` | 429 |

Validation errors keep Laravel's `{ "message", "errors": { field: [..] } }` shape.

Rate limits:

- `test` and `connect` endpoints: `DB_CONNECTIONS_CONNECT_ATTEMPTS` per minute per user (default 20).
- Create and update: 30 per minute.

## Security controls

| Requirement | Implementation |
|-------------|----------------|
| Encrypted credential storage | `CredentialEncryptionService`: AES-256-GCM with a dedicated `DB_CREDENTIALS_KEY` (falls back to `APP_KEY`). `DB_CREDENTIALS_PREVIOUS_KEYS` supports rotation. Wired in through the `EncryptedCredential` cast |
| Secure password handling | Password is not mass assignable and is hidden from serialization. Never trimmed. `#[SensitiveParameter]` on every path. `ConnectionConfig` redacts it in dumps and JSON and refuses `serialize()`. The dialog clears it on close |
| No password in responses, logs or frontend state | `ConnectionProfilePresenter` allow-list (`hasPassword` only). Tests assert that neither the password nor its ciphertext appears in API responses, the Inertia page, `laravel.log` or the audit log |
| Backend-only connectivity | The browser only calls `/api/connections/*`. All connections are opened by PHP |
| Authorization and ownership | Route binding scoped to `user_id` (404 for others). `ConnectionProfilePolicy` (permission plus ownership, no role bypass). Covered by cross-user tests on every endpoint |
| Input validation | Form requests: engine enum and availability, host pattern, port 1–65535, no `;`, quotes or control characters in username and database (DSN injection), relative SQLite path without `..`, timeouts bounded by config |
| SSRF protection | `ConnectionPolicy`: DNS resolved once and the validated IP is used to connect (no rebinding). Link-local and metadata (169.254.0.0/16, fd00:ec2::254), "this network", multicast and reserved ranges are always blocked. Loopback is blocked in production. Private-range, CIDR allow-list and block-list are configurable. IPv4-mapped IPv6 is normalized |
| Host and port validation | Validation plus policy. Optional `DB_CONNECTIONS_ALLOWED_PORTS` allow-list |
| Connection timeouts | Connect and query timeouts per profile, clamped to server maximums, and enforced by each driver (tested against real servers) |
| Undecryptable credentials | A changed key or altered ciphertext raises `CredentialUnavailableException` (HTTP 422, `credential_unavailable`), asking the user to enter the password again. Neither the ciphertext nor the decryption error is exposed |
| Safe error responses | `ErrorMessageSanitizer` (credentials, DSNs, hosts). Unexpected exceptions become a generic message. Expected database errors are not written to `laravel.log` |
| Audit | `connection.created/updated/duplicated/deleted/tested/tested_settings/connected/connect_failed/disconnected`, logged with user, connection id, type, host, port, database and outcome. Never credentials |
| CSRF | Session API in the web group; tested with the CSRF middleware enabled |

## Tests

| Suite | What | Needs |
|-------|------|-------|
| `tests/Unit/Database/*` | Policy (SSRF, ports, SQLite paths), sanitizer, registry, catalog, config DTO | nothing |
| `tests/Feature/Database/*` | Connection manager with a fake driver: reuse, reconnect, missing extension, policy before any I/O | nothing |
| `tests/Feature/Connections/*` | API: CRUD, validation, encryption at rest, no-secret responses, cross-user 404s, role permissions, CSRF | nothing |
| `tests/Integration/Drivers/*` | Each driver against a **real** server: connect, disconnect, reconnect, wrong password, unknown user, unknown database, closed port, unresolvable host, connect timeout (unroutable IP), metadata (databases, schemas, tables and views, columns, indexes, FKs), SQL execution with bindings, row cap, DML counts, SQL errors, constraint errors, read-only mode, statement timeout, pagination, binary values, two independent connections | servers in `.env.testing` |
| `tests/Integration/Connections/*` | The HTTP API end to end against real MariaDB and SQLite: lifecycle, per-user state, wrong password, SSRF, loopback policy, timeout, rate limit, no secrets in logs | `DB_IT_MARIADB_*` |

Integration tests read `DB_IT_<ENGINE>_HOST/PORT/USERNAME/PASSWORD` from `.env.testing`, which is gitignored. They create and drop only `dbstudio_it_*` databases and files. A server that is not configured makes its tests skip with the reason; they never pass silently.

```bash
composer test:all            # everything, with pdo_pgsql loaded
composer test:integration    # real-server tests only, skipped ones listed with reasons
npm test && npm run type-check
```

## Known limitations

- **PostgreSQL** is verified against PostgreSQL 18 (`DB_IT_PGSQL_*` in `.env.testing`). Older server versions are untested.
- The PostgreSQL connect-timeout probe bounds the TCP handshake only. A server that accepts TCP but never answers the protocol can still hold the request until PHP's limits.
- **MySQL 8** is not available locally. The MySQL driver is verified against MariaDB 10.1 only. MySQL-8-specific paths (`max_execution_time`, functional indexes, `caching_sha2_password`) are untested.
- MySQL's `max_execution_time` applies to `SELECT` only. Long DML on MySQL is bounded only by PHP's own limits. On MariaDB 10.1, `SLEEP()` is cut off at the limit but returns 1 instead of raising an error.
- SQLite has no statement timeout (see above).
- SSL/TLS:
  - `prefer` and `disable` are available on all network engines; `require` on PostgreSQL only.
  - Certificate verification (`verify_ca` / `verify_full`), certificate upload, MySQL `require` and SSH tunnels are Phase 8. The API rejects them.
  - With pdo_mysql, `prefer` does not negotiate TLS unless the server enforces it. The test result reports whether the session is actually encrypted.
- "Additional parameters" (free-form driver options) are not accepted. Passing them to a DSN would be an injection risk, and no allow-listed option exists yet.
- Connections are private to their owner. Sharing them with other users or roles is part of Phase 9.
- Browsing databases and objects in the explorer is Phase 3. `DatabaseMetadataService` exists and is tested, but has no HTTP endpoint yet.
- No query cancellation from the UI (Phase 4).
