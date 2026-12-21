# Phase 9B Backup and Restore Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Complete database backups kept on the DB Studio server, with history, retention, schedules, downloads and restores (into a new database or the original), run in the background worker by the engines' own tools.

**Architecture:**
- One `BackupStrategy` per engine family behind one interface:
  - MySQL family: `mysqldump` / `mysql`;
  - PostgreSQL: `pg_dump -Fc` / `pg_restore`;
  - CockroachDB: built-in SQL script, restored by the 7B `SqlFileRunner`;
  - SQLite: `VACUUM INTO`, or a SQL script for partial backups.
- Tools run through a `ToolProcess` wrapper (Symfony Process, argument arrays, temp credential files) against a `DatabaseEndpoint` that the connection manager prepares. The endpoint applies the policy checks and opens its own SSH tunnel.
- `BackupRunner` and `RestoreRunner` run as queued jobs on the `backups` queue of the existing `exports` queue connection.
- A Laravel scheduler command queues due schedules.
- The UI is a Backups workspace tab with dialogs, like Exports and Imports.

**Tech Stack:** Laravel 12 / PHP 8.2, Symfony Process (already used by 8B), PHPUnit 11, Vue 3 + TS + Pinia, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-21-phase-9b-backup-restore-design.md` (approved, bc30f96)

## Global Constraints

**Platform and dependencies**
- Laravel 12 and PHP 8.2: no `array_all`, `array_any` or `array_find`.
- No new dependency (Symfony Process is already used).
- Migrations for every app-database change.

**Quality gates**
- Pint, Larastan, vue-tsc, Vitest and `npm run build` stay green.
- Pint command: `vendor/bin/pint app tests routes database config bootstrap/app.php`.
- Larastan command: `php -d memory_limit=2G -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpstan analyse --no-progress --error-format=raw`, and check the exit status.
- Unit+Feature command: `php -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpunit --testsuite Unit,Feature`.

**Test databases and environment**
- Tests may only create or drop `dbstudio_it_*` databases and files.
- The user's MySQL/MariaDB on 3306 holds real databases: integration tests use only `dbstudio_it_*` there, and never touch others.
- Do not modify `php.ini`. Load extensions per process.
- Never echo or commit credentials. Never read secrets from `.env` or `.env.testing`. A script that writes `.env.testing` must not print values.

**Tools and execution**
- Tools are configured by absolute path only (`BACKUP_MYSQLDUMP`, `BACKUP_MYSQL`, `BACKUP_PG_DUMP`, `BACKUP_PG_RESTORE`). There is no lookup on `PATH`.
- The tool's file name must be the expected one, with or without `.exe`.
- Tools run with an argument array, never a shell string.
- Passwords go only into temporary files (0600, private folder): the MySQL option file and the PostgreSQL `PGPASSFILE`. They never go into arguments, environment dumps, logs, errors, the audit log or the history.
- The `.env` keys and their defaults:

  | Key | Default |
  |---|---|
  | `BACKUP_PATH` | `storage/app/backups` |
  | `BACKUP_TIMEOUT` | 7200 |
  | `BACKUP_MIN_FREE_MB` | 2048 |
  | `BACKUP_MAX_TOTAL_GB` | 20 |
  | `BACKUP_SAFETY_DAYS` | 7 |

**Copy fixed by the spec**
- "pg_dump is not configured"
- "pg_dump {tool major} cannot dump a PostgreSQL {server major} server"
- The restore name default is `<source>_restored_<yyyymmdd_hhmm>`.

**Rules fixed by the spec**
- SQL Server and Oracle have no backup. They are shown disabled with a reason.
- "Original database" restore is offered only into the backup's own connection, needs the database name typed exactly, and runs a safety backup first. The safety backup always has structure and data of the touched objects. The restore never starts if the safety backup did not complete. Structure-only backups never go into the original. A data-only restore into the original empties the covered tables first.
- Engine families:
  - MySQL, MariaDB and Aurora MySQL are one family. A restore across MySQL ↔ MariaDB is allowed with a warning.
  - PostgreSQL and Aurora PostgreSQL are one family.
  - CockroachDB and SQLite each restore only into themselves.
- Permissions:
  - A backup needs `database.backup` on the connection, through `ConnectionAccess` (owner only).
  - A restore needs `database.restore` on the target.
  - A deleted connection's backups are reachable only by their creator, while the creator is active and their role holds `database.backup`.
- Commit only when the user asks. User-facing replies are in Cebuano.

## Review Focus

1. **A secret leaking around a tool run:** the password, SSH secret or TLS key in the process command line, in a log line, in the stderr shown to the user, or left in a temporary file after a crash. Test `test_secrets_never_reach_arguments_output_or_leftover_files` (Task 3).
2. **The disk fills up mid-backup** (free space crosses `BACKUP_MIN_FREE_MB`, or the total crosses `BACKUP_MAX_TOTAL_GB`): the tool is stopped, the partial file removed, the status set to failed with "The server does not have enough free disk space for this backup.", and nothing half-written is listed as restorable. Test `test_a_backup_that_runs_out_of_room_stops_and_leaves_no_file` (Task 7).
3. **An original-mode restore whose safety backup fails or is cancelled:** the target database is untouched, and the restore is failed with the safety backup's error. Test `test_original_restore_never_starts_without_a_completed_safety_backup` (Task 8).
4. **A table or database name that looks like an option** (`-x`, `--result-file=/tmp/a`), contains quotes or spaces, or is not in the metadata: refused before any process starts, or passed so it can never be read as an option. Test `test_option_like_and_unknown_names_never_become_arguments` (Task 4).
5. **The worker dies while a backup or restore runs** (killed process, server restart): the row does not stay "running" forever. At the next job or prune it is failed as "The worker stopped while this backup was running.", and its partial file is removed. Test `test_a_stalled_backup_is_failed_and_cleaned` (Task 7).

---

### Task 1: Tool configuration, availability and the engines panel

**Files:**
- Create: `config/backups.php`, `app/Enums/Backup/BackupTool.php`, `app/Data/Backup/BackupLimits.php`, `app/Data/Backup/BackupAvailability.php`, `app/Services/Backup/BackupTools.php`
- Modify: `app/Enums/DatabaseType.php` (`backupTools(): list<BackupTool>`, `supportsBackup(): bool`), `app/Services/Database/EngineCatalog.php` (new key `backup`), `.env.example`, `app/Providers/AppServiceProvider.php` (bind `BackupLimits::fromConfig`)
- Test: `tests/Unit/Backup/BackupToolsTest.php`, `tests/Feature/Backup/EngineCatalogBackupTest.php`

**Interfaces:**
- Produces:
  - `enum BackupTool: string { MySqlDump = 'mysqldump'; MySql = 'mysql'; PgDump = 'pg_dump'; PgRestore = 'pg_restore'; public function envKey(): string }`
  - `BackupLimits(int $minFreeBytes, int $maxTotalBytes, int $timeoutSeconds, int $safetyDays, int $maxPending = 3)`
  - `BackupTools::path(BackupTool): ?string` (null when unset, not absolute, a wrong file name, or not a file)
  - `BackupTools::version(BackupTool): ?string`, from `--version` and cached one hour
  - `BackupTools::availability(DatabaseType $type, ?string $serverVersion = null): BackupAvailability`
  - `final readonly class BackupAvailability(bool $available, ?string $reason, list<array{tool: string, found: bool, version: ?string}> $tools)`
  - `DatabaseType::supportsBackup()`:
    - true for MySQL, MariaDB, PostgreSQL, CockroachDB and SQLite;
    - false for SQL Server and Oracle, with reasons "SQL Server backups are written by the server itself and are not available in DB Studio." and "Oracle backups need Data Pump on the server and are not available in DB Studio.".
  - `DatabaseType::backupTools()`:
    - MySQL and MariaDB: `[MySqlDump, MySql]`;
    - PostgreSQL: `[PgDump, PgRestore]`;
    - CockroachDB and SQLite: `[]`.
  - EngineCatalog `backup` key: `{available: bool, reason: string|null, tools: list<{tool, found, version}>}`.

- [ ] **Step 1: Write the failing tests.**
  - `BackupToolsTest`:
    - `test_a_tool_must_be_an_absolute_path_with_the_expected_name`: a relative path, `/usr/bin/bash` configured as pg_dump, and a missing file all give `path()` null. A temporary file named `pg_dump.exe` (Windows) or `pg_dump` gives its path.
    - `test_missing_tool_reason`: `availability(PostgreSQL)` with nothing configured gives `available=false`, `reason='pg_dump is not configured'`.
    - `test_pg_dump_older_than_the_server_is_refused`: a fake `version()` of "pg_dump (PostgreSQL) 15.4" with server version "17.2" gives the reason `'pg_dump 15 cannot dump a PostgreSQL 17 server'`.
    - `test_sqlite_and_cockroachdb_need_no_tool`.
    - `test_sql_server_and_oracle_are_unavailable_with_their_reason`.
  - `EngineCatalogBackupTest`: `test_engines_prop_carries_backup_availability` asserts the shape for pgsql and sqlsrv.
  - Use a `BackupTools` subclass or an injected `Closure(string $path): ?string` version reader, so no real process runs in unit tests.
- [ ] **Step 2: Run** `php -d extension=pdo_pgsql vendor/bin/phpunit tests/Unit/Backup/BackupToolsTest.php tests/Feature/Backup/EngineCatalogBackupTest.php`. Expected: FAIL (classes missing).
- [ ] **Step 3: Implement** the config file with the env keys from Global Constraints, the enum, the data classes, `BackupTools` and the catalog key.
  - The version reader runs `[path, '--version']` through Symfony Process with a 5 s timeout.
  - It parses the first `\d+(\.\d+)*`.
  - The PostgreSQL major-version rule compares majors only.
  - MySQL versions are not compared.
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 2: Backup data model and storage

**Files:**
- Create:
  - migrations `2026_12_23_000100_create_database_backups_table.php`, `…000200_create_database_restores_table.php`, `…000300_create_backup_schedules_table.php`;
  - enums `app/Enums/Backup/{BackupStatus,BackupKind,BackupContent,RestoreMode,RestoreStatus,ScheduleFrequency}.php`;
  - models `app/Models/{DatabaseBackup,DatabaseRestore,BackupSchedule}.php`;
  - `app/Services/Backup/BackupStorage.php`, `app/Exceptions/Backup/BackupFailedException.php`.
- Modify: `config/filesystems.php` (disk `backups`, root `config('backups.path')`)
- Test: `tests/Unit/Backup/BackupStorageTest.php`

**Interfaces:**
- Produces:
  - **Enums:**
    - `BackupStatus` {Queued 'queued', Running 'running', Completed 'completed', Failed 'failed', Cancelled 'cancelled'}
    - `BackupKind` {Manual 'manual', Scheduled 'scheduled', Safety 'safety'}
    - `BackupContent` {Both 'both', Structure 'structure', Data 'data'}
    - `RestoreMode` {NewDatabase 'new', Original 'original'}
    - `RestoreStatus` {Queued, Running, Completed, CompletedWithWarnings 'completed_with_warnings', Failed, Cancelled}
    - `ScheduleFrequency` {Daily 'daily', Weekly 'weekly'}
  - **`database_backups` columns:**
    - `id` uuid, `connection_profile_id` (nullable, nullOnDelete), `created_by` (FK users), `schedule_id` (nullable, nullOnDelete);
    - `engine`, `server_version`, `database`;
    - `tables` json (null = whole database), `content`, `kind`, `status`, `phase`, `current_object`;
    - `bytes`, `checksum`, `file_path`, `tool`, `tool_version`;
    - `error_code`, `error`;
    - `started_at`, `finished_at`, `heartbeat_at`, `expires_at`, `cancel_requested_at`, timestamps.
  - **`database_restores` columns:**
    - `id` uuid, `backup_id` (FK, cascade), `target_connection_id` (nullable, nullOnDelete), `target_database`;
    - `mode`, `keep_owners` bool, `safety_backup_id` (nullable);
    - `status`, `phase`, `current_object`, `bytes`;
    - `warnings` json, `error_code`, `error`, `created_by`;
    - `started_at`, `finished_at`, `heartbeat_at`, `cancel_requested_at`, timestamps.
  - **`backup_schedules` columns:**
    - `id`, `connection_profile_id` (cascade), `database`, `tables` json, `content`;
    - `frequency`, `weekday` (nullable, 1–7 ISO), `time` ('HH:MM');
    - `keep_last` (nullable), `keep_days` (nullable), `enabled`, `created_by`;
    - `last_run_at`, `last_status`, `next_run_at`, timestamps.
  - **Models:** guarded `['*']`, written with `forceFill` like `DataExport`.
  - **`BackupStorage` methods:**
    - `begin(DatabaseBackup): string`: names `file_path = <uuid>.<ext>`, ensures the folder, calls `assertRoom()`, and returns `<path>.part`.
    - `commit(DatabaseBackup): void`: renames, sets `bytes` and the sha256 `checksum`.
    - `discard(DatabaseBackup): void`, `path(DatabaseBackup): string`, `exists(DatabaseBackup): bool`.
    - `verify(DatabaseBackup): bool`: checks the checksum.
    - `assertRoom(int $bytesSoFar = 0): void`: throws `BackupFailedException('disk_full', 'The server does not have enough free disk space for this backup.')` when free space is below `minFreeBytes`, or when `totalBytes() + $bytesSoFar` exceeds `maxTotalBytes`.
    - `totalBytes(): int`.
    - `extension(DatabaseType, BackupContent, bool $wholeDatabase): string`:
      - MySQL family: `sql.gz`;
      - PostgreSQL: `dump`;
      - SQLite: `sqlite.gz` (whole database and both) or `sql.gz`;
      - CockroachDB: `sql.gz`.
  - `BackupFailedException(string $errorCode, string $message)` is a safe message.

- [ ] **Step 1: Write the failing tests** `test_begin_commit_records_size_and_checksum`, `test_verify_detects_a_changed_file`, `test_assert_room_refuses_below_min_free_or_over_total` (inject a free-space reader `Closure(string): int|false` into `BackupStorage` for the test), `test_discard_removes_part_and_file`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Backup/BackupStorageTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** the migrations, enums, models and `BackupStorage`. The disk root comes from `config('backups.path')` (default `storage_path('app/backups')`).
- [ ] **Step 4: Run** it again, then `php artisan migrate --pretend` against a scratch SQLite to see the SQL. Expected: PASS, and the pretend run lists the three tables.

### Task 3: Safe tool execution and database endpoints

**Files:**
- Create: `app/Services/Backup/Process/ToolWorkspace.php`, `app/Services/Backup/Process/ToolProcess.php`, `app/Data/Backup/ToolResult.php`, `app/Data/Database/Connection/DatabaseEndpoint.php`
- Modify: `app/Services/Database/DatabaseConnectionManager.php` (public `endpoint()`)
- Test: `tests/Unit/Backup/ToolProcessTest.php`, `tests/Unit/Backup/ToolWorkspaceTest.php`, `tests/Feature/Backup/DatabaseEndpointTest.php`

**Interfaces:**
- Produces:
  - **`ToolWorkspace`:**
    - `ToolWorkspace::create(): self` makes a private folder under `storage/app/backups/.work/<random>`, mode 0700.
    - `file(string $name, #[SensitiveParameter] string $contents): string` writes the file with mode 0600 and returns its path. The name must match `[a-z0-9_.-]+`.
    - `destroy(): void` deletes everything, is idempotent, and is also registered with `register_shutdown_function`.
  - **`ToolProcess`:**
    - `run(list<string> $command, array<string,string> $env, ?iterable<string> $input, Closure(string $line): void $onStderrLine, Closure(): void $check, int $timeoutSeconds, ?string $stdoutPath = null): ToolResult`
    - It uses Symfony Process with the array form.
    - `$check` is called at least once a second. It throws to stop, and the process tree is then killed.
    - stdout is streamed to `$stdoutPath` when it is given; gzip compression is the caller's choice.
    - stderr lines are scrubbed by `ToolProcess::scrub(string $line, list<string> $secrets): string`, which replaces each secret with `[redacted]`.
  - `ToolResult(int $exitCode, list<string> $stderrTail)` keeps the last 50 scrubbed lines.
  - **`DatabaseConnectionManager::endpoint(ConnectionConfig $config): DatabaseEndpoint`:**
    - It runs the same `prepare()` (policy and resolved address) as `connection()`.
    - It opens a tunnel of its own when `ssh` is set (not shared with the pool).
    - It returns `DatabaseEndpoint(string $host, int $port, ConnectionConfig $config, Closure $release)`, with `release(): void` stopping its tunnel.
    - It is refused (`ConnectionFailedException`) for file-based engines.

- [ ] **Step 1: Write the failing tests:**
  - `test_secrets_never_reach_arguments_output_or_leftover_files` (Review Focus 1):
    - A fake tool script (a PHP script run as `[PHP_BINARY, script]`) prints its argv and environment keys to stdout, and a line containing the password to stderr.
    - Assert that the password appears neither in the command array nor in the result's stderr tail (it shows `[redacted]`).
    - Assert that the workspace folder no longer exists after `destroy()`, including after an exception thrown inside `$check`.
  - `test_check_can_stop_a_running_tool`: a fake tool sleeps 30 s, the check throws after 1 s, and `run()` returns within 5 s by rethrowing.
  - `test_timeout_stops_the_tool`.
  - `test_workspace_file_names_are_restricted`.
  - `DatabaseEndpointTest`:
    - `test_endpoint_applies_the_connection_policy`: a blocked host (169.254.169.254) is refused with the same error as `connection()`.
    - `test_endpoint_returns_host_and_port`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Backup tests/Feature/Backup/DatabaseEndpointTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Reuse `openTunnel()` for the endpoint's own tunnel.
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 4: MySQL and MariaDB strategy

**Files:**
- Create: `app/Contracts/Backup/BackupStrategy.php`, `app/Data/Backup/BackupContext.php`, `app/Data/Backup/RestoreContext.php`, `app/Data/Backup/RestoreOutcome.php`, `app/Services/Backup/BackupProgress.php`, `app/Services/Backup/BackupStopped.php`, `app/Services/Backup/Strategies/MySqlBackupStrategy.php`, `app/Services/Backup/BackupStrategyFactory.php`
- Test: `tests/Unit/Backup/MySqlBackupStrategyTest.php`, `tests/Integration/Backups/MariaDbBackupTest.php`

**Interfaces:**
- Produces:
  - **The `BackupStrategy` interface:**
    ```php
    interface BackupStrategy {
        public function tool(): ?BackupTool;          // the backup tool, for the history
        public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void;
        public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome;
        public function createDatabase(ConnectionConfig $config, string $name): void;   // refuses an existing name
        public function databaseExists(ConnectionConfig $config, string $name): bool;
        public function emptyTables(ConnectionConfig $config, string $database, list<TableReference> $tables): void;
    }
    ```
  - **Context and outcome data:**
    - `BackupContext(ConnectionConfig $config, string $database, list<TableReference> $tables /* [] = whole */, BackupContent $content, ?string $serverVersion)`
    - `RestoreContext(ConnectionConfig $config, string $database, BackupContent $content, list<TableReference> $tables, bool $keepOwners, DatabaseType $sourceEngine)`
    - `RestoreOutcome(list<string> $warnings)`
  - **`BackupProgress`:**
    - `phase(string)`, `object(?string)`, `bytes(int)`;
    - `check(): void` throws `BackupStopped('cancelled'|'timeout')` and calls `BackupStorage::assertRoom($bytes)`;
    - `heartbeat` is saved at most every 2 s.
  - `BackupStrategyFactory::for(DatabaseType): BackupStrategy` throws `BackupFailedException('backup_unsupported', <the type's reason>)`.
  - **MySqlBackupStrategy backup arguments:**
    - `[mysqldump, --defaults-extra-file=<ws>/my.cnf, --single-transaction, --routines, --triggers, --events, --hex-blob, --default-character-set=utf8mb4, --verbose]`;
    - plus `--no-data` (structure) or `--no-create-info --skip-triggers --no-create-db` (data);
    - then `<database>`, followed by `--tables` and the table names for a tables scope (never `--databases`, which would add `CREATE DATABASE`/`USE` and tie the dump to its source name).
    - stdout is gzip-compressed to the part path.
    - `my.cnf` holds `[client]` with user, password, host, port and the TLS options: `ssl-ca`, `ssl-cert` and `ssl-key` as files; `ssl-mode` for MySQL; `ssl` / `ssl-verify-server-cert` for MariaDB. When a mode has no equivalent, the backup is refused with "This TLS mode cannot be used by mysqldump.".
  - **MySqlBackupStrategy restore:**
    - The `.sql.gz` is streamed into `[mysql, --defaults-extra-file=…, <database>]`.
    - When `keepOwners` is false, `DEFINER=\`…\`@\`…\`` clauses are removed by a line filter on the stream (regex `/DEFINER\s*=\s*(`[^`]*`|'[^']*'|\S+)@(`[^`]*`|'[^']*'|\S+)\s*/i`).
    - `emptyTables` runs `SET FOREIGN_KEY_CHECKS=0; TRUNCATE …; SET FOREIGN_KEY_CHECKS=1` through the driver.

- [ ] **Step 1: Write the failing unit tests:**
  - `test_backup_arguments_per_content_and_scope` asserts the exact argument arrays for whole/both, tables/structure and data.
  - `test_option_like_and_unknown_names_never_become_arguments` (Review Focus 4):
    - `BackupContext` construction goes through `BackupStrategyFactory::validateNames(list<string> $known, string $database, list<string> $tables)`, which refuses unknown names with "Table x does not exist in shop.".
    - Names starting with `-` are refused with "Names that begin with “-” cannot be backed up by mysqldump." even when they exist.
    - Quotes and spaces are passed as one argument each.
  - `test_password_only_in_the_option_file` reads the written `my.cnf` and the command.
  - `test_definers_are_stripped_only_without_keep_owners`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Backup/MySqlBackupStrategyTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** the strategy, the contexts, `BackupProgress` and the factory.
- [ ] **Step 4: Write the integration test** `MariaDbBackupTest`. It extends the `MySqlFamilyIntegrationTestCase` setup and is skipped unless `BACKUP_MYSQLDUMP` and `BACKUP_MYSQL` are set.
  - Create `dbstudio_it_backup_src` with: a table with rows; a view; a procedure; a trigger; a table named `odd name`.
  - Back up the whole database, restore it into `dbstudio_it_backup_new`, and compare tables, views, routines, triggers and row counts.
  - Then a data-only backup of one table.
  - Drop only `dbstudio_it_backup_*`.
  - Add the two non-secret tool paths to `.env.testing` with a script that prints nothing: `C:/xampp8/mysql/bin/mysqldump.exe` and `C:/xampp8/mysql/bin/mysql.exe`. Use the same for MariaDB 3307 if its client is separate; otherwise one pair.
- [ ] **Step 5: Run** `php -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit tests/Unit/Backup/MySqlBackupStrategyTest.php tests/Integration/Backups/MariaDbBackupTest.php`. Expected: PASS (the integration test passes on 3307, or on 3306 with `dbstudio_it_*` only).

### Task 5: PostgreSQL strategy

**Files:**
- Create: `app/Services/Backup/Strategies/PostgreSqlBackupStrategy.php`
- Test: `tests/Unit/Backup/PostgreSqlBackupStrategyTest.php`, `tests/Integration/Backups/PostgreSqlBackupTest.php`

**Interfaces:**
- Consumes: Task 4's interface. Task 3's `ToolProcess`, `ToolWorkspace` and `DatabaseEndpoint`.
- Produces:
  - **Backup:** `[pg_dump, -Fc, --verbose, --no-password, -h, host, -p, port, -U, user, -d, <database>]`, plus `--schema-only` or `--data-only`, plus `-t <schema.table>` for each table.
    - It runs with `PGPASSFILE=<ws>/pgpass` (line `host:port:*:user:password`, with `\` and `:` escaped).
    - TLS goes through `PGSSLMODE` and `PGSSLROOTCERT` / `PGSSLCERT` / `PGSSLKEY` files. The key file is mode 0600, as libpq requires.
    - stdout goes to the part path, uncompressed: the custom format is already compressed.
  - **Restore:** `[pg_restore, --verbose, --no-password, -h, host, -p, port, -U, user, -d, <target>]`, without `--exit-on-error`, so ignored errors become warnings. Add `--clean --if-exists` in original mode for "both"; add `--no-owner --no-privileges` when `keepOwners` is false; add `--data-only` for data content.
    - A non-zero exit with stderr containing `errors ignored on restore: N` is a `RestoreOutcome` with warnings (the `pg_restore: error:` lines, scrubbed, max 50).
    - Any other non-zero exit throws `BackupFailedException('restore_failed', <last error line>)`.
  - **Version:** before the backup, `BackupTools::availability(PostgreSQL, $serverVersion)` must be available. Otherwise the backup is refused with its reason.

- [ ] **Step 1: Write the failing unit tests:**
  - `test_pg_dump_arguments_per_content_and_scope`.
  - `test_pgpass_escapes_and_is_private`.
  - `test_restore_arguments_for_modes_and_owners`.
  - `test_ignored_errors_are_warnings_and_other_failures_fail`, which uses a fake `ToolProcess` result.
  - `test_pg_dump_older_than_the_server_refuses_before_running`.
- [ ] **Step 2: Run** the unit test file. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Write the integration test** `PostgreSqlBackupTest`, skipped unless `BACKUP_PG_DUMP` and `BACKUP_PG_RESTORE` are set and the PG test credentials exist.
  - Use the same object set as Task 4 in `dbstudio_it_backup_src`, plus a sequence and a function.
  - Restore into `dbstudio_it_backup_new` with keep owners off, then compare.
  - Add the non-secret paths `C:/Program Files/PostgreSQL/18/bin/pg_dump.exe` and `pg_restore.exe` to `.env.testing` the same silent way.
- [ ] **Step 5: Run** `php -d extension=pdo_pgsql vendor/bin/phpunit tests/Unit/Backup/PostgreSqlBackupStrategyTest.php tests/Integration/Backups/PostgreSqlBackupTest.php`. Expected: PASS.

### Task 6: SQLite and CockroachDB strategies (built in)

**Files:**
- Create: `app/Services/Backup/Strategies/SqliteBackupStrategy.php`, `app/Services/Backup/Strategies/CockroachDbBackupStrategy.php`
- Modify: `app/Drivers/CockroachDB/CockroachDbDriver.php` (only if a method to list `SHOW CREATE ALL TABLES` statements does not exist: `createAllStatements(string $database): list<string>`)
- Test: `tests/Unit/Backup/SqliteBackupStrategyTest.php`, `tests/Integration/Backups/CockroachDbBackupTest.php`

**Interfaces:**
- Consumes:
  - the 7A `SqlScript` (with `SqlWriter`) for the data and the partial SQLite scripts;
  - the 7B `SqlFileRunner::run(DatabaseDriverInterface, string $path, ImportProgress, ?ConnectionConfig)` for script restores (adapt the progress through a small `ImportProgress` subclass or an adapter that forwards to `BackupProgress`);
  - Task 4's interface.
- Produces:
  - **SQLite:**
    - Whole database with "both": `VACUUM INTO '<part>.sqlite'` through the driver (the app-side call, not user SQL; the 6B `SqliteStatementGuard` does not apply). The file is then gzip-compressed into the part.
    - Partial backups: an SQL script of the chosen tables with 7A `SqlScript`, plus `CREATE VIEW` / `CREATE TRIGGER` from `sqlite_master` for whole-database structure.
    - New-database restores write a new file `<target>.sqlite` inside the first allowed SQLite folder. The name must match `[A-Za-z0-9_-]+`, and the file must not exist.
    - Original restores replace the file (after the safety backup) by copying to a temp file and renaming it.
    - Script restores run through `SqlFileRunner`.
    - `createDatabase` for SQLite creates the empty file in the allowed folder.
  - **CockroachDB:**
    - Structure comes from `SHOW CREATE ALL TABLES` (it orders tables, views and sequences and adds `ALTER … ADD CONSTRAINT` at the end), plus `SHOW CREATE FUNCTION` / `PROCEDURE` for routines from `getRoutines()` where the server has them.
    - Data is written with 7A `SqlScript` (content `data`).
    - Restores go through `SqlFileRunner` into the target database (created with `CREATE DATABASE` + quoted identifier).
  - The `tool()` of both strategies returns null: the history says "built in".

- [ ] **Step 1: Write the failing tests:**
  - `SqliteBackupStrategyTest` (real SQLite files in `storage/app/sqlite/dbstudio_it_*`):
    - `test_whole_backup_and_restore_into_a_new_file_keeps_everything` (tables, a view, a trigger, rows).
    - `test_structure_only_script_has_no_rows`.
    - `test_original_restore_replaces_the_file`.
    - `test_restore_names_must_stay_inside_the_allowed_folder` (`../x` and `a/b` are refused).
  - `CockroachDbBackupTest`: skipped when the CockroachDB test server (26258) is not reachable. It covers a backup and a restore into `dbstudio_it_backup_new`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Backup/SqliteBackupStrategyTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command, plus `tests/Integration/Backups/CockroachDbBackupTest.php` (skipped without its server). Expected: PASS / skipped.

### Task 7: Starting and running backups

**Files:**
- Create: `app/Services/Backup/BackupService.php`, `app/Services/Backup/BackupRunner.php`, `app/Services/Backup/BackupAccess.php`, `app/Jobs/RunBackup.php`, `app/Data/Backup/BackupRequest.php`
- Modify:
  - `app/Services/Export/ExportWorkerMonitor.php`: running backups and restores count as "busy";
  - `app/Providers/AppServiceProvider.php`: binds the factory and the strategies;
  - `routes/console.php`: no change yet (Task 9).
- Test: `tests/Feature/Backup/BackupRunTest.php`, `tests/Unit/Backup/BackupAccessTest.php`, `tests/Fixtures/Backup/FakeBackupStrategy.php`

**Interfaces:**
- Consumes: Tasks 2–6.
- Produces:
  - `BackupRequest(string $database, list<string> $tables, BackupContent $content)`.
  - **`BackupService::start(User $user, ConnectionProfile $profile, BackupRequest $request, BackupKind $kind = Manual, ?BackupSchedule $schedule = null): DatabaseBackup`:**
    - It checks `Gate::forUser($user)->authorize(database.backup, $profile)`.
    - It refuses an unsupported engine.
    - It validates the database and table names against the driver metadata (`getDatabases()`, `getTables()`) through `BackupStrategyFactory::validateNames`.
    - It refuses when there are more than `maxPending` queued or running backups for the user, or when a backup of the same connection and database is already running ("A backup of shop is already running.").
    - It creates the row (queued) and dispatches `RunBackup($id)`.
    - It audits `backup.queued` with `{connection_id, database, scope, content, kind}`.
  - `BackupService::cancel(User, DatabaseBackup): DatabaseBackup` sets `cancel_requested_at` on a running backup, or cancels a queued one directly. It audits `backup.cancelled`.
  - `BackupService::delete(User, DatabaseBackup): void` checks `BackupAccess::canDelete`, discards the file, deletes the row and audits `backup.deleted`.
  - **`BackupRunner::run(string $backupId): void`:**
    - It holds the cache lock `backups:<profile>:<database>` for the timeout.
    - It re-checks permission as the creator at run time (`Gate::forUser`). Without it the backup fails with "You no longer may back up this connection.".
    - It builds `ConnectionConfig` from the profile and gets the server version through the driver.
    - It runs the strategy, commits, sets `expires_at` (from the schedule's `keep_days`, or `BACKUP_SAFETY_DAYS` for safety backups) and audits `backup.completed` with `{bytes, duration_ms}`.
    - On a `BackupFailedException` or `BackupStopped`, it discards the file, sets the status and the sanitised error, and audits `backup.failed` / `backup.cancelled`.
    - It always releases the endpoint and the workspace.
  - `BackupRunner::failStalled(): int` fails backups that are running with `heartbeat_at` older than `ExportWorkerMonitor::SILENT_SECONDS`, using "The worker stopped while this backup was running.", and discards their files. `RunBackup::handle` calls it first.
  - **`BackupAccess`:**
    - `canSee(User, DatabaseBackup): bool`
    - `canDownload(User, DatabaseBackup): bool`
    - `canDelete(User, DatabaseBackup): bool`
    - `canRestoreFrom(User, DatabaseBackup): bool`
    - With a live connection: `database.backup` on it. With a deleted connection: the creator, active, with role `database.backup`. Delete: the creator, or `database.backup` on the connection. A safety backup cannot be deleted while its restore is queued or running.
  - `RunBackup` is on queue connection `ExportWorkerMonitor::QUEUE_CONNECTION`, queue `backups`, with `tries = 1`.

- [ ] **Step 1: Write the failing tests** (use `FakeBackupStrategy`, bound for the `sqlite` type in the test container, which writes N bytes in chunks calling `$progress->check()`):
  - `test_owner_backup_completes_with_size_checksum_and_audit`.
  - `test_shares_and_users_without_permission_cannot_start`: a write share, a read share and a Read-Only owner each get 403.
  - `test_unknown_table_is_refused_before_queueing`.
  - `test_one_backup_per_database_at_a_time`.
  - `test_cancel_stops_a_running_backup_and_removes_the_file`.
  - `test_a_backup_that_runs_out_of_room_stops_and_leaves_no_file` (Review Focus 2): the fake free-space reader drops below the minimum after the 2nd chunk. Assert the status is failed, `error_code` is `disk_full`, the message is the one above, and no file or `.part` exists.
  - `test_a_stalled_backup_is_failed_and_cleaned` (Review Focus 5).
  - `test_runner_rechecks_permission_as_the_creator`: the creator is deactivated after queueing.
  - `BackupAccessTest`: the deleted-connection rules, and the safety-backup delete rule.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Feature/Backup/BackupRunTest.php tests/Unit/Backup/BackupAccessTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 8: Restores

**Files:**
- Create: `app/Services/Backup/RestoreService.php`, `app/Services/Backup/RestoreRunner.php`, `app/Jobs/RunRestore.php`, `app/Data/Backup/RestoreRequest.php`, `app/Enums/Backup/EngineFamily.php`
- Test: `tests/Feature/Backup/RestoreTest.php`

**Interfaces:**
- Consumes: Task 7 (`BackupService::start` with `BackupKind::Safety`, `BackupRunner::run`, `BackupAccess`).
- Produces:
  - `EngineFamily::of(DatabaseType): EngineFamily` with MySql (mysql, mariadb), PostgreSql (pgsql), CockroachDb, Sqlite. `crossFlavourWarning(DatabaseType $from, DatabaseType $to): ?string` returns "This backup comes from MariaDB; MariaDB dumps often fail to load into MySQL." (and the reverse).
  - `RestoreRequest(ConnectionProfile $target, RestoreMode $mode, string $database, ?string $confirmation, bool $keepOwners)`.
  - **`RestoreService::start(User, DatabaseBackup, RestoreRequest): DatabaseRestore`** checks, in order, each with a 422 field error:
    - `BackupAccess::canRestoreFrom`.
    - `database.restore` on the target (403).
    - The backup is completed and `BackupStorage::verify()` holds ("This backup file is damaged or missing.").
    - The family matches.
    - Original mode only when the target is the backup's connection and `database === backup.database`.
    - The confirmation equals the database name exactly.
    - Structure-only into original is refused: "A structure-only backup would empty these tables; restore it into a new database."
    - New mode: the name matches the engine's identifier rule and does not exist (`databaseExists`): "Database x already exists."
    - One restore per target database at a time.
    - It creates the row and dispatches `RunRestore`. It audits `restore.started` with `{backup_id, target_connection_id, database, mode, keep_owners}`.
  - **`RestoreRunner::run(string $restoreId)`:**
    - It re-checks permissions.
    - Original mode, phase "safety backup": it runs `BackupService::start(..., BackupKind::Safety)` synchronously through `BackupRunner::run`, with scope = the backup's tables (or whole) and content = Both. If its status is not completed, the restore fails with "The safety backup failed: {its error}. The database was not changed." and nothing else runs.
    - Data content in original mode: `emptyTables` for the backup's tables (or all tables of the database when whole).
    - New mode: `createDatabase`.
    - Phase "restoring": the strategy's `restore`.
    - Warnings give status `completed_with_warnings`.
    - It flushes the target's metadata cache (`MetadataCache::forget…` for the connection).
    - It audits `restore.completed` / `restore.failed`.
    - On a failure in original mode, the error adds "Restore from safety backup {date} to go back." when a safety backup exists.

- [ ] **Step 1: Write the failing tests** (FakeBackupStrategy records the calls in order):
  - `test_new_database_restore_creates_then_restores`.
  - `test_original_restore_needs_the_exact_name`.
  - `test_original_restore_only_into_its_own_connection`.
  - `test_original_restore_never_starts_without_a_completed_safety_backup` (Review Focus 3): the fake strategy fails the safety backup, and it is also cancelled. Assert that no `restore`, `emptyTables` or `createDatabase` call happened, the status is failed, and the message is the one above.
  - `test_structure_only_never_goes_into_the_original`.
  - `test_data_only_original_empties_covered_tables_after_the_safety_backup` (call order: safety backup → emptyTables → restore).
  - `test_other_family_is_refused_and_mariadb_to_mysql_warns`.
  - `test_existing_new_database_name_is_refused`.
  - `test_warnings_give_completed_with_warnings`.
  - `test_damaged_file_is_refused`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Feature/Backup/RestoreTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 9: Schedules, retention and pruning

**Files:**
- Create: `app/Services/Backup/BackupScheduleService.php`, `app/Services/Backup/ScheduleClock.php`, `app/Services/Backup/BackupRetention.php`, `app/Console/Commands/RunDueBackups.php` (`backups:run-due`), `app/Console/Commands/PruneBackups.php` (`backups:prune`)
- Modify: `routes/console.php` (`backups:run-due` every minute with `withoutOverlapping()`, `backups:prune` daily)
- Test: `tests/Unit/Backup/ScheduleClockTest.php`, `tests/Feature/Backup/BackupScheduleTest.php`

**Interfaces:**
- Produces:
  - `ScheduleClock::next(ScheduleFrequency, ?int $weekday, string $time, CarbonImmutable $after, string $timezone): CarbonImmutable` returns the first time after `$after` in the app timezone.
  - **`BackupScheduleService`:**
    - `create(User, ConnectionProfile, array $data): BackupSchedule` with `database`, `tables`, `content`, `frequency`, `weekday`, `time`, `keep_last` (1–365 or null) and `keep_days` (1–3650 or null). At least one of `keep_last` and `keep_days` is required. It needs `database.backup` on the connection.
    - `update(User, BackupSchedule, array $data)`.
    - `delete(User, BackupSchedule, bool $deleteBackups)`: when false, the schedule's backups with no `expires_at` get `now + (keep_days ?? 30) days`.
    - Audits `backup_schedule.created`, `backup_schedule.updated` and `backup_schedule.deleted`.
  - **`backups:run-due`:**
    - For each enabled schedule with `next_run_at <= now`: prune that schedule first (`BackupRetention::prune(BackupSchedule)`), then start a backup as `created_by` (kind Scheduled).
    - It sets `last_run_at` and `next_run_at = next(after: now)` once, so a missed run runs once.
    - If starting fails (no permission, inactive creator, already running), it records a failed backup row with that reason ("Skipped: …"), sets `last_status`, and audits `backup.failed`.
  - **`BackupRetention::prune(BackupSchedule): int`** deletes:
    - completed backups of the schedule beyond `keep_last`, newest kept;
    - any backup with `expires_at <= now`.
  - `backups:prune` prunes everything expired and every schedule, and audits one `backups.pruned` `{removed}`.

- [ ] **Step 1: Write the failing tests:**
  - `ScheduleClockTest`:
    - `test_daily_next_run_today_or_tomorrow`.
    - `test_weekly_next_run_on_the_weekday`.
    - `test_timezone_is_the_app_timezone` (Asia/Manila vs UTC).
  - `BackupScheduleTest`:
    - `test_due_schedule_starts_a_backup_as_its_creator`.
    - `test_missed_runs_run_once`.
    - `test_creator_without_access_records_a_skipped_failure`.
    - `test_keep_last_and_keep_days_prune`.
    - `test_deleting_a_schedule_with_and_without_its_backups`.
    - `test_validation_needs_one_retention_rule`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Backup/ScheduleClockTest.php tests/Feature/Backup/BackupScheduleTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 10: HTTP API

**Files:**
- Create:
  - `app/Http/Controllers/Api/BackupController.php`, `app/Http/Controllers/Api/RestoreController.php`, `app/Http/Controllers/Api/BackupScheduleController.php`;
  - `app/Http/Presenters/BackupPresenter.php`;
  - `app/Http/Requests/Backup/{StartBackupRequest,StartRestoreRequest,SaveBackupScheduleRequest}.php`.
- Modify: `routes/api.php` (bindings `backup`, `restore` and `backupSchedule`, each limited to rows the user can see), `app/Providers/AppServiceProvider.php` (rate limiter `backups`: 10/min per user)
- Test: `tests/Feature/Backup/BackupApiTest.php`

**Interfaces:**
- Produces (all under `/api`, auth + `password.current`):
  - **Backups:**
    - `POST connections/{connection}/backups` `{database, tables?: string[], content}` → 201 `{data: Backup}`, throttle `backups`.
    - `GET backups?connection=&database=` → `{data: Backup[], worker: {status}, tools: …}`: the 100 newest the user can see, with running progress.
    - `POST backups/{backup}/cancel`, `DELETE backups/{backup}`.
    - `GET backups/{backup}/download`: streamed, `Content-Disposition` with `<database>_<yyyymmdd_hhmm>.<ext>`. `verify()` runs first and gives 409 "This backup file is damaged or missing.". Audits `backup.downloaded`.
  - **Restores:**
    - `POST backups/{backup}/restore` `{connection, mode, database, confirmation?, keep_owners}` → 201 `{data: Restore}`.
    - `GET restores` returns the 50 newest of the user's own restores.
    - `POST restores/{restore}/cancel`.
  - **Schedules:**
    - `GET backup-schedules?connection=`.
    - `POST connections/{connection}/backup-schedules`.
    - `PUT backup-schedules/{backupSchedule}`.
    - `DELETE backup-schedules/{backupSchedule}?delete_backups=0|1`.
  - **`BackupPresenter::backup()`:** `{id, connection: {id, name}|null, engine, database, tables, content, kind, status, phase, currentObject, bytes, error, createdBy: {id, name}, startedAt, finishedAt, expiresAt, tool, toolVersion, canDownload, canDelete, canRestore, scheduleId}`. It has no file path.
  - `BackupPresenter::restore()` and `BackupPresenter::schedule()` follow the same shape.
  - Unknown or invisible ids give 404.

- [ ] **Step 1: Write the failing tests:**
  - `test_backup_endpoints_need_permission_and_hide_other_users_rows` (404 for another owner's backup, 403 for a share).
  - `test_download_streams_and_audits_and_refuses_a_damaged_file`.
  - `test_presented_backup_has_no_file_path_or_secret`: the JSON has no `file_path`, no password and no host key.
  - `test_restore_validation_errors_are_field_errors`.
  - `test_schedule_crud_and_delete_with_backups`.
  - `test_backup_throttle`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Feature/Backup/BackupApiTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `vendor/bin/phpunit tests/Feature/Backup`. Expected: PASS.

### Task 11: Interface

**Files:**
- Create:
  - `resources/js/types/backups.ts`, `resources/js/services/backups.ts`, `resources/js/stores/backups.ts`;
  - `resources/js/components/backup/{BackupDialog,RestoreDialog,ScheduleDialog}.vue`;
  - `resources/js/components/workspace/tabs/BackupsTab.vue`;
  - specs next to each.
- Modify:
  - `resources/js/types/workspace.ts` (TAB_KINDS += `'backups'`), `resources/js/stores/workspace.ts` (title "Backups"), `resources/js/components/workspace/tabRegistry.ts`;
  - `resources/js/composables/useAppCommands.ts`: `backup` opens BackupDialog; `restore` opens the Backups tab; disabled reasons from engine `backup.reason`, permission and worker;
  - `resources/js/components/explorer/ExplorerPanel.vue`: database node menu "Backup…" and "Backups";
  - `resources/js/components/explorer/EngineStatusList.vue`: tool status line;
  - `resources/js/types/index.ts`: `DatabaseEngine.backup`;
  - `resources/js/layouts/AppLayout.vue`: the store watches running backups like exports.

**Interfaces:**
- Consumes: Task 10's JSON shapes, and `useConnectionPermissions(connectionId).can('database.backup' | 'database.restore')`.
- Produces:
  - **BackupDialog:**
    - connection and database (preselected);
    - Whole database / Chosen tables, with a checklist from `explorer/objects`;
    - Structure and data / Structure only / Data only;
    - "Start backup".
  - **RestoreDialog:**
    - target connection: same family, `can('database.restore')`;
    - mode: New database (default name `<source>_restored_<yyyymmdd_hhmm>`) or Original database. Original is disabled with the reason when the target is another connection or the content is structure only.
    - the typed-name field appears in Original mode, and Restore stays disabled until it matches exactly;
    - the "Keep owners and privileges" checkbox (default on for the same connection, off otherwise);
    - the summary and warnings: cross-flavour, "objects created after the backup are left", and "covered tables are emptied" for data only.
  - **BackupsTab:**
    - Backups section: status, a progress line (phase, current object, bytes), kind, scope, size, creator and date. Actions Restore…, Download, Delete, and Cancel while running.
    - Schedules section: next run, last result, retention. New, Edit, Pause/Resume, Delete; Delete asks whether to delete the backups too.
    - An empty state, and a "No worker running" note.
  - **ScheduleDialog:** frequency, weekday, time, keep last, keep days (at least one), scope and content.

- [ ] **Step 1: Write the failing specs:**
  - `BackupDialog.spec.ts`: it sends `{database, tables, content}`, and a tables scope with none ticked keeps Start disabled.
  - `RestoreDialog.spec.ts`:
    - Original is disabled for another connection and for structure only.
    - The typed name must match exactly.
    - Keep owners defaults to on for the same connection and off for another.
    - The default new name follows the pattern.
  - `BackupsTab.spec.ts`:
    - progress lines;
    - actions follow `canDownload`, `canDelete` and `canRestore`;
    - cancel while running;
    - schedule delete asks about the backups;
    - no edit of finished rows.
  - `useAppCommands.spec.ts`: Backup is disabled with the engine's reason (sqlsrv) and enabled for an owner on pgsql with tools found.
  - `ScheduleDialog.spec.ts`: Save is disabled until one retention rule is set.
- [ ] **Step 2: Run** `npx vitest run resources/js/components/backup resources/js/components/workspace/tabs/BackupsTab.spec.ts resources/js/composables/useAppCommands.spec.ts`. Expected: FAIL.
- [ ] **Step 3: Implement.** Follow the ExportsTab layout and the ConfirmDeleteConnectionDialog confirmation style.
- [ ] **Step 4: Run** the same command and `npm run -s type-check`. Expected: PASS, exit 0.

### Task 12: Docs and all checks

**Files:**
- Create: `docs/phase-9b-backup-restore.md`. It covers:
  - engines and tools;
  - configuration (paths, limits);
  - the worker command `queue:work exports --queue=exports,backups --tries=1 --timeout=0`, or a separate backups worker;
  - the scheduler requirement (`schedule:run` every minute);
  - restore modes and their rules;
  - permissions;
  - storage, retention and the disk guard;
  - no encryption at rest (recommend an encrypted volume);
  - known limits from spec §4.
- Modify: `README.md` (9B bullet, status), `.env.example` (already in Task 1)

- [ ] **Step 1: Write the docs.**
- [ ] **Step 2: Run all checks:** Pint, Larastan, Unit+Feature, Vitest, vue-tsc and `npm run build`. Run the Integration suite in the background. Expected: green, apart from servers that are not running.
- [ ] **Step 3: Browser check** (dev app DB migrated after a backup copy):
  1. Set the tool paths in `.env`. They are not secrets, but tell the user which lines are added.
  2. Back up a `dbstudio_it_*` database on MariaDB and on PostgreSQL. Watch the progress, download the file, and restore it into a new database.
  3. Restore it into the original with the typed name. The safety backup appears.
  4. Create a schedule and run `php artisan backups:run-due` with the clock moved by the test setting, or a schedule due now.
  5. The Audit Log shows each step.
  6. Delete only the `dbstudio_it_*` databases afterwards.
