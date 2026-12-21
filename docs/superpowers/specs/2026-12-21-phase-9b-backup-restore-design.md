# Phase 9B — Backup and restore (design)

Status: approved by the user on 2026-12-21. Phase 9 (Administration) is split into three parts:
- **9A:** users, permissions, sharing and audit. Merged as PR #13.
- **9B:** backup and restore, including scheduled backups (this document).
- **9C:** monitoring.

## 1. Intent

CLAUDE.md §11 asks for database backup and restore:
- full, selected-table, structure-only and data-only backups;
- scheduling and history;
- restore, with progress and error reporting.

All of this must use safe process execution: allowlisted executables, validated arguments, timeouts, and restricted filesystem access.

Today DB Studio can export tables to SQL (7A) and run SQL files (7B). Neither is a backup:
- views, procedures, functions, triggers and events are left out;
- nothing is kept, scheduled or listed.

The Backup and Restore buttons exist but are disabled ("Available in Phase 9").

The point of 9B (my reading, not contradicted by the user) is two things. A team can get a database back after a mistake. Important databases get regular copies without anyone remembering to make them.

## 2. Decisions made with the user

1. **Backups are kept on the DB Studio server.** Every backup has a history entry, retention rules apply, and a backup can be downloaded or restored straight from the list. The user chose this over "download only" and over "both".
2. **A backup is complete:** tables (structure and data), views, procedures, functions, triggers and events, as far as each engine has them. The user chose this over "tables only" and over "complete when a tool exists, otherwise tables only".
3. **The restore target is chosen at each restore:**
   - **A new database** is the default, safe choice.
   - **The original database** needs the user to type its name to confirm. DB Studio first takes an automatic safety backup of its current state, and the restore does not start if that safety backup fails.
4. **Approach A: the engines' own tools, run in the background worker.**
   - `mysqldump`/`mysql` for MySQL and MariaDB.
   - `pg_dump`/`pg_restore`/`psql` for PostgreSQL.
   - The rejected alternatives are listed in §3.

## 3. Approaches considered

- **A. Native tools in the background worker (chosen).**
  - Gives complete, engine-faithful backups.
  - Needs the tools installed on the DB Studio server, in a version that suits the database server.
  - Tools are configured by absolute path and run without a shell.
- **B. PHP only, extending the 7A SQL export with view, routine and trigger definitions.**
  - Needs no tools.
  - Silently misses sequences, types, extensions, events, grants and partitions. This fails goal 2 ("complete").
- **C. A with B as a fallback.** Rejected together with B, by decision 2.

## 4. Goals, non-goals, anti-goals

**Goals**

1. Back up one database of a connection:
   - the whole database or chosen tables;
   - structure and data, structure only, or data only.
2. Keep every backup on the server, with a history: who made it, when, scope, size, duration, status and error.
3. Restore a backup into a new database or into the original one (§2.3), with progress and clear errors.
4. Scheduled backups, daily or weekly at a chosen time, with retention.
5. Download a backup file.
6. Audit every backup, restore, download, delete and schedule change.

**Non-goals (documented as known limits)**

- SQL Server and Oracle backups. SQL Server's `BACKUP DATABASE` writes to the database server's own disk, and Oracle needs Data Pump on the server. Both are disabled with that reason, like the other unsupported features.
- Whole-server backups (all databases, roles, users and grants: `pg_dumpall`, `mysqldump --all-databases`).
- Point-in-time recovery, WAL or binlog shipping, incremental backups.
- Cloud or remote backup destinations (S3, SFTP).
- Restoring into a different engine.
- Restoring single tables out of a MySQL/MariaDB backup. The dump is one script. PostgreSQL may allow it later through `pg_restore -t`, but 9B restores the whole backup.

**Anti-goals (would be failures even if it "works")**

- A database password, SSH secret or private key appearing in a process argument list, a log, an error message, the audit log, a backup file name or the history.
- Any user-provided value reaching a shell, or a process other than the configured tools.
- A restore into the original database that starts without the typed confirmation, or without a successful safety backup.
- The DB Studio server's disk filling up because of backups. The C: drive of the development machine is 97% full, and production servers fill up too.
- Shared users, or users without the permission, starting, downloading or restoring backups.

## 5. Design

### 5.1 Engines and tools

| Engine | Backup | Restore | Notes |
|---|---|---|---|
| MySQL, MariaDB (incl. Aurora MySQL) | `mysqldump --single-transaction --routines --triggers --events` | `mysql` client | Selected tables: table list. Structure only: `--no-data`. Data only: `--no-create-info --skip-triggers --no-create-db`. |
| PostgreSQL (incl. Aurora PostgreSQL) | `pg_dump -Fc` (custom format, compressed) | `pg_restore` | Selected tables: `-t schema.table` for each. Structure only: `--schema-only`. Data only: `--data-only`. |
| CockroachDB | built in, no tool (`pg_dump` does not support CockroachDB) | DB Studio's SQL runner (the 7B `SqlFileRunner`) | Structure comes from `SHOW CREATE ALL TABLES` (tables, views and sequences) plus user-defined functions and procedures where the server has them. Data comes through the 7A SQL writer. |
| SQLite | `VACUUM INTO` a new file (a consistent copy, run by the app) | file copy into a new file inside the allowed SQLite folder, or replacing the original after confirmation | Selected tables, structure only and data only: `VACUUM INTO` copies everything, so these use the 7A SQL export path plus the views and triggers from `sqlite_master`. |
| SQL Server, Oracle | not available (§4) | — | Shown disabled with the reason. |

Tool configuration lives in `config/backups.php` and `.env`:

- One absolute path per tool: `BACKUP_MYSQLDUMP`, `BACKUP_MYSQL`, `BACKUP_PG_DUMP`, `BACKUP_PG_RESTORE`. There is no default lookup on `PATH`.
- The file name must be the expected one (`mysqldump`/`mysqldump.exe`, `pg_dump`/`pg_dump.exe`, …), like the SSH binary rule of 8B.

The **engines panel** shows each tool as found or missing, with its version (from `--version`, cached).

- When a tool is missing or unusable, Backup is disabled with the reason ("pg_dump is not configured" / "pg_dump 15 cannot dump a PostgreSQL 17 server").
- `pg_dump` refuses a server newer than itself, so the check compares major versions before starting. For MySQL/MariaDB a version mismatch is only a warning.

### 5.2 Running a tool safely

- Tools run through Symfony Process with an **argument array**, never a shell string. Every user-chosen value is validated against the connection's metadata before it becomes an argument: database name and table names must exist in the explorer metadata.
- **Credentials:**
  - MySQL/MariaDB get the password through a temporary option file (`--defaults-extra-file`, mode 0600, in a private temporary folder).
  - PostgreSQL gets it through a temporary `PGPASSFILE`.
  - Both files are deleted in `finally` and by a shutdown function, as 8B does for SSH keys.
  - Passwords never appear in argument lists or environment dumps in logs.
- **TLS:** the connection's CA, client certificate and key (8A) are written to the same private folder and passed with the tool's options (`--ssl-ca`/`--ssl-cert`/`--ssl-key`/`--ssl-mode`; `PGSSLMODE`, `PGSSLROOTCERT`, `PGSSLCERT`, `PGSSLKEY`). The TLS mode maps to the tool's equivalent. Where a tool cannot express a mode, the backup is refused with the reason, never silently downgraded.
- **SSH tunnels (8B):** DB Studio opens the tunnel itself (`SshTunnelFactory::open`), and the tool connects to `127.0.0.1:<local port>`. The tunnel is stopped when the job ends.
- **Network policy:** the host and port allow-list checks of Phase 2 run before any tool starts, as for every connection.
- **Limits:**
  - a timeout per run (`BACKUP_TIMEOUT`, default 2 hours);
  - Cancel stops the process tree;
  - the tool's stderr is kept (truncated, with secrets scrubbed) for the error message;
  - the exit code decides success.

### 5.3 Storage and retention

- **Location:** backup files live under `storage/app/backups/` (`BACKUP_PATH` may move them, e.g. to another disk). They are never in `public/`.
- **Names:** files are named by the backup's UUID. Database names never appear in paths.
- **Compression:** MySQL dumps are gzip-compressed while they are written. PostgreSQL custom format is already compressed. SQLite copies are gzip-compressed after the copy.
- **Integrity:** a SHA-256 checksum is stored with the history entry and checked before a restore or download.
- **Disk guard:**
  - A backup does not start, and fails cleanly mid-way, when the free space would drop below `BACKUP_MIN_FREE_MB` (default 2048).
  - It also stops when the backups would exceed `BACKUP_MAX_TOTAL_GB` (default 20).
  - Partial files are removed.
- **Retention:**
  - Per schedule: keep the last N backups and/or backups younger than X days.
  - Manual backups are kept until someone deletes them.
  - Safety backups taken before a restore are kept 7 days (`BACKUP_SAFETY_DAYS`).
  - A daily `backups:prune` removes expired files and records one audit entry.
- **At rest:** the files are not encrypted by the app (my call). Encrypting them with `APP_KEY` would make every backup useless if that key is lost or rotated, which is the moment backups are needed. They are protected like the app database (storage folder, no web access, permission-checked downloads). The documentation recommends an encrypted disk or volume.

### 5.4 History

There is a new table `database_backups` with these columns:
- `id` (UUID), `connection_profile_id` (nullable, kept when the connection is deleted);
- engine, server version and source database name;
- scope (whole | tables, with the table list), content (both | structure | data);
- kind (manual | scheduled | safety), `schedule_id`, `created_by`;
- status (queued, running, completed, failed, cancelled), with started, finished and duration;
- bytes, checksum, tool and tool version;
- a sanitised error, and `expires_at`.

Restores are recorded in a `database_restores` table:
- backup id, target connection and database, mode (new | original), "keep owners";
- safety backup id, status (queued, running, completed, completed with warnings, failed, cancelled), timings, the sanitised error or warnings, and who ran it.

### 5.5 Restore

The restore dialog asks for three things:

1. **Target connection.** It defaults to the backup's own connection. Another connection of the same engine family is allowed if the user may restore on it (my call: restoring production backups into a staging connection is a common need). The families (my call, builder check):
   - MySQL, MariaDB and Aurora MySQL form one family. A restore across flavours (MariaDB ↔ MySQL) is allowed, with a warning that such dumps often fail.
   - PostgreSQL and Aurora PostgreSQL form one family.
   - CockroachDB and SQLite each restore only into their own engine, because their backup formats differ.
2. **Mode.**
   - **New database** (default): the name defaults to `<source>_restored_<yyyymmdd_hhmm>`. DB Studio creates it with the engine's `CREATE DATABASE`; for SQLite it creates a new file in the allowed folder. If the database already exists, the restore is refused.
   - **Original database** is offered only when the target is the backup's own connection (my call, builder check): a same-named database on another server was never the "original". The user types the database name to confirm.

     A safety backup (kind safety) runs first, and the restore starts only if it completed. The safety backup always has **structure and data** of the objects the restore will touch: the whole database for a whole-database backup, and the backup's tables for a selected-tables backup. It never copies a partial backup's content.

     What "original" does depends on the backup's content (my call, builder check):
     - **Structure and data:** the replace described below.
     - **Data only:** the covered tables are emptied (`TRUNCATE`/`DELETE`, after the safety backup), then reloaded. The dialog says so.
     - **Structure only:** not allowed into the original, because recreating the tables would wipe their data. It can go only into a new database.

     "Replace" means:
     - the objects in the backup are recreated (`DROP … IF EXISTS` / `pg_restore --clean --if-exists`);
     - objects created after the backup are left as they are.

     The dialog says so.
3. **Confirmation summary:** engine, source, target, the size, and whether the target already has tables.

During the restore:
- The restore runs in the worker with the same safety rules as §5.2.
- Progress shows the phase (safety backup → restoring → done), the current object when the tool reports it (verbose output), and bytes read.
- On failure the error is shown and recorded. For "original" mode the message names the safety backup to restore from.
- **Owners, privileges and definers** (my call, builder check). There is one option, "Keep owners and privileges":
  - It is on by default for a restore into the backup's own connection, and off by default for another connection.
  - When it is off, PostgreSQL uses `pg_restore --no-owner --no-privileges`, and MySQL/MariaDB strip the `DEFINER=` clauses while streaming the dump into `mysql`, so the objects belong to the restoring user.
- **Warnings.** `pg_restore` exits non-zero when it ignored errors (for example a missing role). Such a restore is recorded as **completed with warnings**, with the warning lines shown, not as failed. A restore is **failed** when the tool stopped, or when its output shows no object was restored.
- Metadata caches of the target connection are flushed after a restore.

### 5.6 Schedules

A new table `backup_schedules` holds:
- connection, database, scope, content;
- frequency (daily | weekly + day of week), time (in the app timezone);
- `keep_last` (N), `keep_days`, enabled, `created_by`, `last_run_at`, `next_run_at`.

Running and failures:
- `backups:run-due` runs every minute from the Laravel scheduler (the same `schedule:run` that 9A's `audit:prune` already needs). It queues the due ones.
- A missed run (the server was down) runs once at the next tick. Runs are not caught up one by one.
- Each backup records its `expires_at` when it completes (from `keep_days`). `keep_last` is applied by the prune.
- Before each scheduled run, that schedule's expired and surplus backups are pruned (my call, builder check). This frees space before the disk guard is checked. The daily `backups:prune` covers everything else.
- **Deleting a schedule** asks whether to delete its backups too (my call, builder check):
  - If yes, they are deleted.
  - If no, they keep their `expires_at`. Backups without one, which only `keep_last` was limiting, get `keep_days` or 30 days from the deletion, so they are not kept forever.
- A schedule runs **as its creator**, re-checked at run time. If the creator is inactive, or no longer may back up that connection, the run is recorded as failed with the reason and the schedule stays.
- One backup per connection and database at a time. A schedule whose previous run is still going skips with a recorded reason.

### 5.7 Permissions

Backups (whether to start them, see them, download them or delete them):
- **Start:** a backup needs `database.backup` on the connection. Through `ConnectionAccess`, that means the owner (write shares exclude backup and restore, 9A).
- **See:** the history of a connection is visible to those who may back it up.
- **Download:** needs `database.backup` on the backup's connection at the moment of download.
- **A deleted connection's backups** (my call, builder check): only their creator sees them, and only while the creator is active and their role still holds `database.backup`. The creator can download them, delete them, or restore them into a connection where they hold `database.restore`. Nobody else can reach them; administrators manage users, not other people's files.
- **Delete:**
  - the person who made the backup, or anyone who may back up the connection;
  - safety backups can be deleted only after the restore that made them has finished.

Restore and schedules:
- **Restore** needs `database.restore` on the target connection, and access to the backup as for download.
- **Schedules** are managed by those who may back up the connection. After an ownership transfer (9A), the schedules and backups go with the connection, and they run as the new owner from the next run on (my call).

Other rules:
- Backups of a deleted connection stay in the history of the person who made them, until retention or deletion. They can be restored into another connection of the same engine.
- Everything is audited:
  - `backup.queued`, `backup.completed`, `backup.failed`, `backup.cancelled`, `backup.downloaded`, `backup.deleted`;
  - `restore.started`, `restore.completed`, `restore.failed`;
  - `backup_schedule.created`, `backup_schedule.updated`, `backup_schedule.deleted`;
  - `backups.pruned`.

  None of them contain secrets.

### 5.8 Worker

Backups and restores are queued jobs on a new `backups` queue.
- **Worker:** the documented worker command covers it (`queue:work … --queue=exports,backups`), or a separate worker for long backups. The docs show both.
- **Concurrency:** the job holds a cache lock per connection and database.
- **Worker health:** the same worker health check as exports (7A) shows "no worker running" in the Backups tab.

### 5.9 Interface

- **Tools → Backup…** (and right-click on a database in the explorer → Backup…) opens the backup dialog:
  - connection and database (preselected from the explorer);
  - scope: whole database or chosen tables, with a checklist;
  - content: structure and data, structure only, or data only;
  - "Start backup".
- **Tools → Backups / Restore…** opens a **Backups** workspace tab with two sections:
  - **Backups:** a list with status and live progress, kind, scope, size, created by and date. Actions: Restore…, Download, Delete; Cancel while running. Filters by connection and database.
  - **Schedules:** each schedule with its next run, last result and retention, plus New / Edit / Pause / Delete.
- **Restore dialog:** as described in §5.5.
- **Unavailable cases** are disabled with their reason:
  - engines without support;
  - a missing tool;
  - a tool too old for the server;
  - no permission;
  - no worker.

## 6. Testing

**Unit**
- Argument building for every engine and option. Passwords never appear in the argument list, and the option and pass files have the right contents and permissions.
- Validation of names against metadata.
- Tool version checks.
- Retention selection.
- Due-schedule calculation, including weekly runs, missed runs and the timezone.
- Disk-guard decisions.

**Feature** (process runner faked)
- Every permission rule.
- History and status transitions.
- Cancel; a timeout; a failed exit.
- The safety backup before an "original" restore, and the refusal when it fails.
- The typed-name confirmation.
- A schedule running as a creator who lost access.
- Download checksum, and audit entries.

**Integration** (real tools, only `dbstudio_it_*` databases and files)
- MariaDB (`mysqldump`/`mysql`): backup → restore to a new database → compare tables, views, routines, triggers and row counts. Then the original-mode restore with its safety backup.
- PostgreSQL (`pg_dump`/`pg_restore`): the same.
- CockroachDB: the built-in path, when its test server runs.
- SQLite: `VACUUM INTO` and restore.
- A backup through the SSH test server.
- A TLS connection (8A test servers).

**Frontend (Vitest)**
- Backup dialog, Backups tab (progress, actions, disabled reasons), restore dialog (typed confirmation, modes), schedule editor.

**Browser**
- A real backup and restore of a `dbstudio_it_*` database on MariaDB and PostgreSQL.

## 7. Constraints

- Laravel 12 and PHP 8.2 (no `array_all`), no new dependency (Symfony Process is already used), migrations for every app-database change.
- Pint, Larastan, vue-tsc, Vitest and the build stay green.
- Tests may only create or drop `dbstudio_it_*` databases and files. The user's MySQL on 3306 holds real databases: integration tests use only `dbstudio_it_*` databases there, as before, and never touch others.
- Do not modify `php.ini`. Load extensions per process.
- Never echo or commit credentials. `.env` and `.env.testing` are not read for secrets by the assistant.

## 8. Left to the builder

- Class names and how the per-engine backup strategies are split (one strategy per engine family behind one interface, like the drivers).
- The exact progress parsing of each tool's verbose output.
- How the CockroachDB built-in backup lists functions and procedures on server versions that have them.
- Page layout details of the Backups tab, following the Exports and Imports tabs.
