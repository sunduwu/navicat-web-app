# DB Studio

A browser-based database management workspace inspired by Navicat. See `CLAUDE.md` for the full product vision and roadmap.

**Status:** Phases 1 (Foundation) to 8 (Advanced engines) are complete: 8A (SQL Server and SSL certificates), 8B (CockroachDB and SSH tunnels) and 8C (Oracle core, untested on a real server). Phase 9 (Administration) is complete: 9A (users, permissions, sharing, audit log), 9B (backup and restore) and 9C (server monitor). Phase 10 (Production readiness) follows.

- Phase 2 adds MySQL, MariaDB, PostgreSQL and SQLite drivers, encrypted connection profiles, and the connection API and UI. See [docs/phase-2-database-connectivity.md](docs/phase-2-database-connectivity.md) for the architecture, API, security controls and tests.
- Phase 3 adds the lazily loaded database explorer (databases, schemas, tables, views, procedures, functions, triggers) with a metadata cache and database-wide object search, a Structure tab for columns, indexes and foreign keys, and a Definition tab for routine and trigger source. See [docs/phase-3-database-explorer.md](docs/phase-3-database-explorer.md).
- Phase 4 adds query tabs with a Monaco SQL editor: run a script, the selection or the statement at the cursor; stop a running query; results in a virtualised grid with per-statement messages and error markers; formatting, autocomplete from the explorer metadata, run history and saved scripts. See [docs/phase-4-sql-workspace.md](docs/phase-4-sql-workspace.md).
- Phase 5 adds a data tab per table and view: server-side paging, sorting, filters and search; inline editing, new and deleted rows kept pending until reviewed as SQL and applied in one transaction; copy and export of rows. See [docs/phase-5-data-management.md](docs/phase-5-data-management.md).
- Phase 6A adds the table designer: create, alter, rename, truncate and drop tables; columns, primary key, indexes, foreign keys and options, with an engine-specific SQL preview, destructive-change acknowledgement and stale-structure detection. See [docs/phase-6a-table-designer.md](docs/phase-6a-table-designer.md).
- Phase 6B adds object management: views, materialized views, procedures, functions and triggers edited as their `CREATE` statement with a checked preview; running routines with bound parameters; and table Analyze, Optimize and Vacuum. See [docs/phase-6b-object-management.md](docs/phase-6b-object-management.md).
- Phase 7A adds background exports of tables, selected rows, several tables and full query results to CSV, TXT, JSON, XML, SQL and Excel. They need a queue worker: see [docs/phase-7a-export.md](docs/phase-7a-export.md).
- Phase 8A adds Microsoft SQL Server (2016 SP1 or later) as a full engine, and uploaded TLS certificates (CA, client certificate, key) with verify modes for PostgreSQL, MySQL and MariaDB. SQL Server needs the `pdo_sqlsrv` extension in the web server and the worker: see [docs/phase-8a-sqlserver-ssl.md](docs/phase-8a-sqlserver-ssl.md).
- Phase 8B adds CockroachDB (v24.1 or later) as a full engine, and SSH tunnels for every network engine through the OpenSSH client, with password or key login and the server's host key trusted per connection. See [docs/phase-8b-cockroachdb-ssh.md](docs/phase-8b-cockroachdb-ssh.md).
- Phase 8C adds Oracle Database (12.2 or later) through `pdo_oci` and the Oracle Instant Client: connections by service name or SID, the explorer, the SQL editor with Oracle's COMMIT model, and the data tab with record editing. The table designer, object editor, export and import are not available for Oracle yet. Built without an Oracle server: it is marked untested on a real server, and its integration tests are ready but skipped. See [docs/phase-8c-oracle.md](docs/phase-8c-oracle.md).
- Phase 7B adds imports: CSV, TXT, JSON, XML and Excel files into an existing or a new table (column mapping, preview, duplicates, bad rows reported or skipped, rejected rows to download), and SQL files run statement by statement. The same worker reads and imports them: see [docs/phase-7b-import.md](docs/phase-7b-import.md).
- Phase 9A adds administration. Administrators manage users in the app (create, edit, deactivate, reset passwords), with no escalation beyond their own permissions. The Super Administrator edits the permissions of each role. Owners share connections read-only or read-write with chosen users, who never see the credentials. Sensitive operations go to a database audit log that the app shows, with retention. See [docs/phase-9a-users-access.md](docs/phase-9a-users-access.md).
- Phase 9B adds backup and restore with each engine's own tools (`mysqldump`/`mysql`, `pg_dump`/`pg_restore`; built in for SQLite and CockroachDB). Backups of a whole database or chosen tables are kept on the server with their history, downloaded, and restored into a new database or over the original after a safety backup and a typed confirmation. Daily or weekly schedules keep the last N backups or those younger than X days. Tools run without a shell and without passwords on the command line, and a disk guard keeps backups from filling the server. See [docs/phase-9b-backup-restore.md](docs/phase-9b-backup-restore.md).
- Phase 9C adds a server monitor for every engine except SQLite: the server's sessions with their queries, state and blocking session, refreshed every five seconds while the tab is on screen; its status and variables; and the background jobs of the connection. Queries can be stopped and sessions killed after a confirmation, with checks that the right one is hit and an audit entry. Passwords in queries and variables are masked. See [docs/phase-9c-monitoring.md](docs/phase-9c-monitoring.md).
- Verification is still incomplete: MySQL has only been tested against MariaDB 10.1 (no MySQL 8 server is available); PostgreSQL and SQLite are tested against real servers.

## Stack

| Layer    | Technology |
|----------|------------|
| Backend  | Laravel 12, PHP 8.2+ (8.3 recommended for production) |
| Frontend | Vue 3 + TypeScript, Inertia.js v3, Pinia, Tailwind CSS v4, lucide icons |
| App DB   | SQLite locally; PostgreSQL or MySQL 8 / MariaDB 10.3+ in production |
| Quality  | PHPUnit, Larastan (level 8), Pint (PSR-12/Laravel), vue-tsc, Vitest |

## Getting started (local)

```bash
composer install
npm install
cp .env.example .env          # then set DEV_ADMIN_PASSWORD
php artisan key:generate
php artisan migrate
php artisan db:seed           # creates admin@dbstudio.test (local only)
npm run build                 # or: npm run dev (HMR)
php artisan serve
php artisan queue:work exports --queue=exports,backups --tries=1 --timeout=0   # in a second terminal: runs exports, imports, backups and restores
```

`composer install` needs PHP's `zip` extension. Where `php.ini` does not load it, use `php -d extension=zip` as described in [docs/phase-7a-export.md](docs/phase-7a-export.md#starting-the-worker).

SQL Server connections need `pdo_sqlsrv` in both processes. Load it with `-d extension=pdo_sqlsrv_82_ts_x64` on `artisan serve` and on `queue:work`, as [docs/phase-8a-sqlserver-ssl.md](docs/phase-8a-sqlserver-ssl.md#loading-pdo_sqlsrv) shows.

There is no public registration. To create users:

```bash
php artisan app:create-user admin@example.com --name="Jane Admin" --role=super_admin
```

Roles: `super_admin`, `admin`, `dba`, `developer`, `read_only` (the default).

## Quality checks

```bash
php artisan test                        # PHPUnit unit + feature (+ integration, skipped without servers)
composer test:all                       # all suites with pdo_pgsql loaded (real servers from .env.testing)
                                        # SQL Server tests also need -d extension=pdo_sqlsrv_82_ts_x64
vendor/bin/phpstan analyse              # Larastan, level 8
vendor/bin/pint --test                  # code style
npm run type-check                      # vue-tsc
npm test                                # Vitest component/unit tests
npm run build                           # production bundle
```

## Architecture (Phase 1)

```
app/
├── Contracts/Database/DatabaseDriverInterface.php   # contract every engine driver implements
├── Drivers/<Engine>/                                # one folder per engine (empty until Phase 2/8)
├── Enums/                                           # Role, Permission, DatabaseType, DatabaseObjectType
├── Exceptions/Database/                             # typed driver exceptions
├── Data/Database/                                   # typed DTOs: ConnectionConfig (secrets redacted), metadata, QueryResult
├── Services/Database/DatabaseConnectionManager.php  # the only way to open user connections (reuse, reconnect, events)
├── Services/Database/ConnectionPolicy.php           # SSRF protection + SQLite path restrictions
├── Services/Database/DriverRegistry.php             # engine → driver class map (config/database-drivers.php)
├── Services/Database/EngineCatalog.php              # real availability: driver registered + PHP extension loaded
├── Http/Controllers/{Auth,Settings}/                # thin controllers
├── Http/Middleware/                                 # Inertia sharing, security headers/CSP, active-user check
├── Listeners/RecordAuthenticationActivity.php       # auth events → "audit" log channel
└── Console/Commands/CreateUserCommand.php

resources/js/
├── pages/            # Inertia pages: Auth/Login, Workspace/Index
├── layouts/          # AppLayout (menu bar, toolbar, resizable explorer, tabs, messages, status bar), GuestLayout
├── components/
│   ├── explorer/     # lazy-loading tree (flat rows, keyboard nav), engine status list
│   ├── workspace/    # tab bar (drag reorder, context menu), tab registry, tab views
│   ├── layout/       # MenuBar, MainToolbar, StatusBar, OutputPanel
│   └── ui/           # MenuList, ContextMenu
├── composables/      # useTheme, useResizable, useShortcuts, useExplorerTree, useAppCommands, useContextMenu
├── stores/           # workspace tabs (persisted per user), layout, messages
├── types/            # shared server↔client contracts
└── utils/
```

### Adding a database driver (Phase 2+)

See [app/Drivers/README.md](app/Drivers/README.md) for the driver contract, the rules every driver must follow and the checklist. Limits and the network policy for user connections live in `config/database-connections.php`.

### Security baseline

- Session regeneration on login, per-account and per-IP login throttling, inactive-account lockout, session invalidation of deactivated users, and logout of other devices on password change.
- Gates for each permission, configurable per role (Phase 9A), and checked per connection for shared connections. Inactive users are denied everything. `role` is not mass-assignable.
- Shared Inertia props are whitelisted and never include a password hash or tokens.
- Security headers on every response. A strict nonce-based CSP, HSTS and HTTPS-forcing are enabled automatically when `APP_ENV=production`.
- Encrypted sessions. Sensitive operations go to the `audit_logs` table and `storage/logs/audit-*.log`; credentials are never logged.

## Known limitations

- Local PHP is 8.2 (XAMPP), so the project pins Laravel 12. CLAUDE.md targets PHP 8.3+. Upgrade the runtime, then Laravel 13, when deploying.
- The XAMPP MariaDB (10.1) is too old for Laravel 12, so local development uses SQLite for the application database.
- Features from later phases are shown as disabled controls labelled with their phase. None are simulated.
- No E2E (Playwright) tests yet. Docker/Nginx/Supervisor deployment files are not created yet.
