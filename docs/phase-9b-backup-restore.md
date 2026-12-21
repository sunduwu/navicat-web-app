# Phase 9B: backup and restore

Phase 9B backs up one database of a connection with the engine's own tools, keeps the backup on the DB Studio server with its history, restores it into a new database or over the original one, and runs backups daily or weekly with retention. Every step is audited.

## Engines and tools

| Engine | Backup | Restore |
|---|---|---|
| MySQL, MariaDB (and Aurora MySQL) | `mysqldump` (`--single-transaction --hex-blob --default-character-set=utf8mb4`; routines, triggers and events for a whole database), gzip-compressed as it is written | the `mysql` client, fed the unzipped dump |
| PostgreSQL (and Aurora PostgreSQL) | `pg_dump --format=custom` (compressed by the tool) | `pg_restore` |
| CockroachDB | built in: `SHOW CREATE ALL TYPES / TABLES` plus routines, then the data through the SQL writer of 7A | DB Studio's SQL runner (7B) |
| SQLite | whole database with data: SQLite's online backup API, then gzip; anything else: an SQL script with the tables, views and triggers | file replace (checked first) or the SQL runner |
| SQL Server, Oracle | not available | not available |

SQL Server writes its backups to the database server's own disk, and Oracle needs Data Pump on the server, so DB Studio does not offer them. The menus show the reason.

The engines panel in the explorer shows, for each engine, the tools found and their versions, or why backups cannot be made. Backup is disabled with that reason. Two examples are "pg_dump is not configured" and "pg_dump 15 cannot dump a PostgreSQL 17 server". `pg_dump` refuses a newer server, so the major versions are compared before a PostgreSQL backup starts.

## Configuration

The tools are never looked up on `PATH`. Give each one as an absolute path in `.env`. The file name must be the tool's own (`mysqldump`/`mysqldump.exe`, …).

```dotenv
BACKUP_MYSQLDUMP=/usr/bin/mysqldump
BACKUP_MYSQL=/usr/bin/mysql
BACKUP_PG_DUMP=/usr/lib/postgresql/17/bin/pg_dump
BACKUP_PG_RESTORE=/usr/lib/postgresql/17/bin/pg_restore

BACKUP_PATH=                 # default storage/app/backups
BACKUP_TIMEOUT=7200          # seconds per backup or restore
BACKUP_MIN_FREE_MB=2048      # free space that must stay on the backup disk
BACKUP_MAX_TOTAL_GB=20       # all backups together
BACKUP_SAFETY_DAYS=7         # how long safety backups are kept
BACKUP_MAX_PENDING=3         # queued or running backups per user
```

Use a `pg_dump` at least as new as your newest PostgreSQL server; it can dump older servers. On Windows with XAMPP the MariaDB clients are in `C:\xampp\mysql\bin`.

## How a tool is run

- **No shell.** Tools run through Symfony Process with an argument array. The database and table names must exist in the connection's metadata before they become arguments. Names starting with `-` are refused.
- **Passwords** never appear in an argument list, an environment dump, a log, an error or the history.
  - MySQL and MariaDB get the password through a temporary option file (`--defaults-extra-file`).
  - PostgreSQL gets it through a temporary `PGPASSFILE`.
  - Both files are written to a private folder (mode 0700, and owner-only ACLs on Windows). They are deleted when the run ends, and by a shutdown function.
  - `PGPASSWORD`, `MYSQL_PWD` and `PGSERVICE` are removed from the tool's environment.
  - The tool's error output is kept for the message, shortened, with the secrets scrubbed.
- **TLS.** The connection's mode and certificate files (8A) are passed with the tool's own options. A mode a tool cannot express is refused, never downgraded.
- **SSH tunnels.** For a connection over SSH (8B), DB Studio opens the tunnel itself, and the tool connects to the tunnel's local port.
- **Network policy.** The host allow-list of Phase 2 applies as for every connection.
- **Limits.** Every run has a timeout (`BACKUP_TIMEOUT`). Cancel stops the tool, and the exit code decides success.

## The worker and the scheduler

Backups and restores are queued on the `backups` queue of the `exports` connection. Either run one worker for exports and backups:

```bash
php artisan queue:work exports --queue=exports,backups --tries=1 --timeout=0
```

or give long backups their own worker, so they do not hold up exports:

```bash
php artisan queue:work exports --queue=backups --tries=1 --timeout=0
```

With Supervisor, add a program like the one in [phase-7a-export.md](phase-7a-export.md) with that command. The Backups tab says "No worker is running" when nothing takes the jobs. Queued backups wait until a worker starts.

Schedules and retention need the Laravel scheduler. The cron entry is the same one the audit log retention of 9A needs:

```cron
* * * * * cd /var/www/dbstudio && php artisan schedule:run >> /dev/null 2>&1
```

It runs `backups:run-due` every minute and `backups:prune` daily. Both can also be run by hand.

## Making a backup

Right-click a database (or, on engines with schemas, a schema) in the explorer and choose **Backup…**, or use **Tools → Backup…**. Choose:

- **What to back up.** The whole database (tables, views, routines, triggers and events where the engine has them), or chosen tables. On PostgreSQL and CockroachDB, tables are chosen within one schema, so right-click the schema.
- **Content:** structure and data, structure only, or data only.

The backup runs in the background. The **Backups** tab shows the phase, the object being written and the bytes so far. Only one backup of a database runs at a time, and each user may have three queued or running.

## Restoring

Choose **Restore…** on a completed backup in the Backups tab. The dialog asks for:

1. **Target connection.** It defaults to the backup's connection. Another connection of the same family is allowed if you may restore there.
   - MySQL and MariaDB form one family. A restore across them is allowed, with a warning that such dumps sometimes fail.
   - PostgreSQL forms its own family.
   - CockroachDB and SQLite restore only into their own engine.
2. **Mode.**
   - **A new database** is the default, except for a data-only backup: a new database has no tables to fill, so a data-only backup goes back only into its original database. Its name is `<source>_restored_<yyyymmdd_hhmm>`. DB Studio creates it, and refuses a name that already exists. For SQLite the new database is `<name>.sqlite` next to the connection's own file.
   - **The original database** is offered only on the backup's own connection, and not for a structure-only backup (recreating the tables would wipe their data). You type the database name to confirm.

     A **safety backup** of what the restore touches (structure and data) runs first, and the restore starts only if it completed. What happens next depends on the backup's content:
     - **Structure and data:** the objects in the backup are recreated (`DROP … IF EXISTS`, or `pg_restore --clean --if-exists`). Objects created after the backup are left as they are.
     - **Data only:** exactly the tables the backup holds are emptied, then reloaded. A whole-database data-only backup records its table list when it is made; other tables, including ones created since, are not touched.

     If a restore fails, its message names the safety backup to restore from.
3. **Keep owners and privileges.** This is on by default for the backup's own connection and off for another one. When it is off, PostgreSQL uses `--no-owner --no-privileges`, and MySQL/MariaDB drop the `DEFINER=` clauses, so objects belong to the restoring user.

`pg_restore` exits with an error when it ignored errors, for example a missing role. Such a restore is recorded as **completed with warnings**, with the lines shown, not as failed. The explorer's cached metadata of the target connection is cleared after a restore.

## Schedules and retention

**Backup Schedule…** on a database, or **New schedule** in the Backups tab with a database selected, makes a schedule:

- daily or weekly (with a weekday), at a time in the app's timezone (`timezone` in `config/app.php`, UTC unless changed);
- a scope and a content, as for a backup;
- how many to keep: the last N backups, backups younger than X days, or both. At least one rule is required.

Running and failures:
- A schedule runs as the user who created it, checked again on every run. If that user is inactive or may no longer back up the connection, the run is recorded as a failed backup "Skipped: …", and the schedule stays.
- A missed run (the server was down) runs once, not once per missed day.
- Before each run, the schedule's own surplus and expired backups are removed, which frees space first.
- **Pause** stops a schedule without deleting it.
- **Delete** asks whether to delete its backups too. Kept backups expire after the schedule's days, or 30 days.

Retention of other backups:
- Manual backups stay until someone deletes them.
- Safety backups are kept for `BACKUP_SAFETY_DAYS`. A safety backup cannot be deleted while its restore runs.
- `backups:prune` removes every expired backup daily, and records one `backups.pruned` audit entry. It also ends backups and restores whose worker stopped.

## Permissions

- **Starting a backup** needs `database.backup` ("Backup databases") on the connection, so only the connection's owner can start one. Shares, even read-write ones, never include backup or restore (9A).
- **Seeing, downloading and deleting** need the same permission on the backup's connection at that moment. The person who made a backup may always delete it.
- **Backups of a deleted connection** are seen only by their creator, while that user's role still holds `database.backup`. The creator can download or delete them, or restore them into another connection of the same engine.
- **Restoring** needs `database.restore` on the target connection, and access to the backup as for a download.
- **Schedules** are managed by those who may back up the connection. When the connection's owner changes (9A), its schedules move with it and run as the new owner.
- **Audit log entries:**
  - `backup.queued`, `backup.completed`, `backup.failed`, `backup.cancelled`, `backup.downloaded`, `backup.deleted`;
  - `restore.started`, `restore.completed`, `restore.failed`;
  - `backup_schedule.created`, `backup_schedule.updated`, `backup_schedule.deleted`;
  - `backups.pruned`.

  None of them hold a secret.

## Storage

- **Location and names.** Files live under `BACKUP_PATH`, never in `public/`. They are named by the backup's id, so database names never appear in paths.
- **Writing.** A file is written as `<id>.part` and renamed when complete. A failed or cancelled backup leaves no file. When a worker is killed, `backups:prune` removes its partial files and its private work folder (which may hold a password file) once they are older than the job timeout plus 10 minutes. A backup or restore whose worker died is marked failed as soon as the next one of that database starts, so it does not block it.
- **Integrity.** A SHA-256 checksum is stored with the history. It is checked before every download and restore: a changed or missing file is refused ("This backup file is damaged or missing.").
- **Disk guard.** A backup does not start, and stops cleanly midway, when the free space would drop below `BACKUP_MIN_FREE_MB`. The same happens when all backups together would pass `BACKUP_MAX_TOTAL_GB`.
- **No encryption at rest.** The files are not encrypted by DB Studio. Encrypting them with `APP_KEY` would make every backup useless if that key is lost or rotated, which is exactly when backups are needed. They are protected like the app database: no web access, and downloads checked against permissions. Put `BACKUP_PATH` on an encrypted disk or volume, and treat backup files like the database they came from.

## Known limits

- **Not supported:**
  - SQL Server and Oracle backups.
  - Whole-server backups (all databases, roles and grants).
  - Point-in-time recovery, WAL or binlog shipping, and incremental backups.
  - Remote destinations such as S3 or SFTP.
  - Restoring into another engine.
- **Whole-backup restores only.** The backup is always restored as a whole. Single tables cannot be restored out of it.
- **mysqldump on Windows.** It may buffer a large table in a temporary file before writing it, so progress can pause on big tables.
- **CockroachDB** backups were not run against a real CockroachDB server in this phase (no test node was running). Sequence positions are not carried, so sequences start again from their start value after a restore. A whole-database backup carries the data of the `public` schema only; tables of other schemas get their structure but no rows.
- **Restores across flavours** (MariaDB ↔ MySQL) can fail on features one has and the other lacks. The dialog warns about this.
- **Cancelling a restore** midway leaves a partly restored database. For the original mode, the safety backup is the way back.

## Tests

- `tests/Unit/Backup`: tool paths and versions, safe process runs, option and password files, and the schedule clock.
- `tests/Feature/Backup`: storage and the disk guard, starting, running and cancelling backups, restores, schedules and retention, permissions, and the HTTP API. These use test doubles in place of the tools.
- `tests/Integration/Backups`: real backups and restores on MariaDB and PostgreSQL (only `dbstudio_it_*` databases). The CockroachDB test is skipped when its node is not running.
- `resources/js`: the Backup, Restore and Schedule dialogs, the Backups tab, and the menu commands.
