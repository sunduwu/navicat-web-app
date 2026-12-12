# Phase 7A — Export

Tables, selected rows, several tables and the full result of a query are exported to CSV, TXT, JSON, XML, SQL or Excel (XLSX). The server writes the file in a background job, so the size of a table is not limited by the browser or by a web request. Import is Phase 7B.

## Starting the worker

Exports wait until a worker runs. It is a separate process:

```bash
php artisan queue:work exports --queue=exports --tries=1 --timeout=0
```

On Windows with XAMPP, where `php.ini` does not load the PostgreSQL and zip extensions:

```powershell
php -d extension=pdo_pgsql -d extension=zip artisan queue:work exports --queue=exports --tries=1 --timeout=0
```

- **Extensions.** The worker needs the PDO driver of each engine it reads, and `zip` for XLSX and for several tables in one archive. The dialog disables what a running worker cannot do. `composer install` also needs `zip`; add `-d extension=zip` in the same way.
- **Time limit.** The job enforces its own limit (`DB_CONNECTIONS_EXPORT_TIMEOUT`), because Windows PHP has no `pcntl`. `--timeout=0` turns off the queue's limit.
- **After a deployment**, run `php artisan queue:restart`. A worker keeps the code it started with.
- **Shared cache.** The worker reports that it is alive through the cache, so the `array` cache store hides it.
- `composer dev` starts a worker too.

On Linux, keep it running with Supervisor. More processes run more exports at the same time:

```ini
[program:dbstudio-exports]
command=php /var/www/dbstudio/artisan queue:work exports --queue=exports --tries=1 --timeout=0
process_name=%(program_name)s_%(process_num)02d
numprocs=2
user=www-data
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=3660
redirect_stderr=true
stdout_logfile=/var/www/dbstudio/storage/logs/exports-worker.log
```

`stopwaitsecs` lets a running export finish before a restart. The web server and the worker must share `storage/app/exports`.

The scheduler deletes expired files every hour:

```
* * * * * cd /var/www/dbstudio && php artisan schedule:run >> /dev/null 2>&1
```

The worker also cleans up before each job, and an expired file is never sent, so a development machine needs no scheduler.

## What the user sees

- **Where it starts.**
  - Explorer: **Export…** on a table or view; **Export Tables…** on a database (MySQL, MariaDB, SQLite), a schema (PostgreSQL) or a Tables group.
  - Data tab: **Export ▸ All Rows…** and **More Formats…**. *CSV* and *JSON* there still download the page or the selected rows directly from the browser.
  - Query result: **Full Result…**. The statement runs again on its own, and every row is written.
  - **Export Wizard** in the toolbar and the Tools menu exports what is selected in the explorer.
- **Dialog.** Rows (all, the current filter, or the selected rows), format, options, and columns or tables. Selected rows need a primary key or a unique key on NOT NULL columns. Pending edits are never exported.
- **Exports tab** (Tools ▸ Exports). Progress, size, warnings and errors, with Cancel, Download and Delete. It refreshes while an export is pending. A message appears in the Messages panel when one ends.
  - *Waiting: no export worker is running* means the worker above is not started.
  - *No progress for N min* means the worker may have been killed. Cancel ends the export.

## Formats

| Format | Content | Options |
|---|---|---|
| CSV | RFC 4180, CRLF | Delimiter, header, text for NULL, encoding, formula protection |
| TXT | Tab-separated. Tab, line breaks and `\` are written as `\t` `\n` `\r` `\\`, NULL as `\N` | Header, encoding |
| JSON | UTF-8 | One array, or one object per line |
| XML | `<rows><row><field name="…">`. NULL is `xsi:nil="true"`; text that XML cannot hold is base64 | — |
| SQL | `INSERT` statements of up to 100 rows and 512 KB in the source engine's syntax | Structure, data or both; `DROP TABLE IF EXISTS`; the table name for a query |
| XLSX | One sheet per 1,048,575 rows | Header |

- **Encodings** (CSV, TXT): UTF-8, UTF-8 with BOM, UTF-16LE, Windows-1252. A character the encoding lacks becomes `?`, and a warning says how many.
- **Formula protection** (CSV, on by default): text starting with `=`, `+`, `-`, `@`, tab or CR gets a leading `'`. This changes the text. Turn it off for a file that will be imported again.
- **Several tables** are one SQL file, or a ZIP with one file per table.
- **Excel.** Text is never a formula. A number with more than 15 digits stays text, because Excel would round it; so do dates. Other numbers and decimals are numbers, so `10.50` shows as `10.5`. A value over 32,767 characters fails the export and names the row and column.
- **Binary values** are written whole: `0x…`, base64 in XML, or the engine's literal in SQL.

### SQL files

- MySQL and MariaDB structure comes from `SHOW CREATE TABLE`, SQLite's from `sqlite_master`. PostgreSQL's is built from the catalog, with owned sequences and comments.
- **Left out, with a warning and a comment in the file:** triggers on every engine; on PostgreSQL also partitions, inheritance, row-level security, privileges and the definitions of custom types.
- PostgreSQL keys, indexes and foreign keys follow the rows. MySQL, MariaDB and SQLite files turn foreign key checks off while they run.
- Generated columns are not inserted. Identity values and sequence positions are kept. With *Data only* on PostgreSQL a sequence is moved forward when needed, never back.
- **Time zones on MySQL and MariaDB.** A file of tables is in UTC, and filters, searches and selected rows mean the times on screen. A *query* runs with the session's own `sql_mode` and time zone, so its file has the times the query tab shows and does not set a time zone.
- SQLite tables that belong to a virtual table (full-text search) are left out with a warning: the virtual table creates and fills them.
- A choice of columns is only possible with *Data only*: the structure is always the whole table. Views and queries give data only.
- The file does not create the schema it was exported from.

## How it works

`ExportService` checks the request against the live database and queues it. `RunExport` hands it to `ExportRunner`, which opens its own connection, starts a read-only transaction and streams the rows to a partial file. The file gets its final name only when it is complete.

- **Memory.** Rows are streamed: unbuffered results on MySQL and MariaDB, a server-side cursor on PostgreSQL. Memory does not grow with the table.
- **Read-only.** The server runs the whole export, including a query export, in a read-only transaction and refuses ordinary writes. On MySQL and MariaDB this is not a complete barrier: a stored procedure that itself switches the session back to read-write can write, and `SELECT … INTO OUTFILE` can write a file on the server if the account has the `FILE` privilege. Use an account with few privileges where that matters.
- **Consistent.** All tables of one export are read from one snapshot on PostgreSQL, SQLite and InnoDB.
- **Cancel** interrupts the running statement, not only the next row.
- **No retries.** A failed export is started again by the user.

## API

Every endpoint needs `data.export`. Another user's export is a 404.

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/connections/{connection}/exports` | Check and queue. A query also needs `sql.execute` |
| GET | `/api/exports` | The user's newest 50 exports and the worker's state |
| POST | `/api/exports/{export}/cancel` | Cancel |
| GET | `/api/exports/{export}/download` | The file |
| DELETE | `/api/exports/{export}` | Remove a finished export and its file |

- **`422`:** `too_many_exports`, `one_statement_only`, `unknown_table`, `unknown_column`, `no_row_key`, `invalid_keys`, `too_many_rows`, `too_many_tables`, or validation errors.
- **`409`:** `already_finished`, `not_ready`, `still_running`. **`410`:** `expired`.

## Limits

| Variable | Default | Meaning |
|---|---|---|
| `DB_CONNECTIONS_EXPORT_MAX_PENDING` | 3 | Queued or running exports per user |
| `DB_CONNECTIONS_EXPORT_MAX_TABLES` | 200 | Tables in one export |
| `DB_CONNECTIONS_EXPORT_MAX_SELECTED_ROWS` | 5000 | Selected rows in one export |
| `DB_CONNECTIONS_EXPORT_MAX_FILE_BYTES` | 2 GiB | Size of one file |
| `DB_CONNECTIONS_EXPORT_MIN_FREE_BYTES` | 500 MiB | Disk space that must stay free |
| `DB_CONNECTIONS_EXPORT_TIMEOUT` | 3600 | Seconds one export may take |
| `DB_CONNECTIONS_EXPORT_RETENTION_HOURS` | 24 | Hours a file is kept |
| `DB_CONNECTIONS_EXPORT_REQUESTS` | 20 | Exports started per user per minute |
| `EXPORT_QUEUE_DRIVER` | `database` | Queue driver |

## Security

- **Exported files are not encrypted on disk.** They are outside the web root under random names, reach only their owner, and are deleted after the retention time. Put `storage/app/exports` on an encrypted volume where that matters.
- What an export was made from (SQL, filter values, keys) is removed from the application database when it ends.
- The permission and the connection's policy are checked again when the job starts.
- Deleting a connection, or changing its engine, host, port, user or file, cancels its exports, so none reads another server than the one it was started on.
- **Audit.** `export.create`, `export.finish`, `export.cancel`, `export.download` and `export.delete` record the tables, format, rows and size. SQL is recorded as a SHA-256, filter values not at all.

## Known limits

- **MySQL 8 is unverified**, as in earlier phases. MariaDB, PostgreSQL 18 and SQLite were tested with real servers. XLSX files were checked with a library, not with Excel.
- A long export holds a read transaction open. On SQLite it can delay writers; on PostgreSQL and InnoDB it delays the cleanup of old row versions.
- MySQL and MariaDB tables that are not InnoDB have no snapshot: rows changed during the export may be missed or mixed.
- A query export runs the statement again, so its rows can differ from those on screen. `USE`, variables and temporary tables from the rest of the script do not apply. A `CALL` that returns several results is refused.
- In a MySQL or MariaDB *query* export, a binary value that happens to be valid UTF-8 is written as text, because the server does not say that the column is binary. Table exports are exact.
- An SQL export of a MySQL or MariaDB *view* runs the view in UTC: one that uses `CURDATE()` or `NOW()` can give other rows than on screen.
- MySQL prints `FLOAT` values with about 6 significant digits.
- The text of PostgreSQL `money` values depends on the server's `lc_monetary`.
- On the single-process development server, a large download blocks other requests.
- Finished entries stay in the list until they are deleted; only their files expire.

## Tests

- `tests/Unit/Export`: the writers, file and sheet names. `tests/Feature/Exports`: the runner, worker state, cleanup and API.
- `tests/Integration`: streaming, snapshots, cancelling and SQL round trips on each engine, and one export through a real `queue:work` process.
- Vitest: `stores/exports.spec.ts`, `components/export/ExportDialog.spec.ts`, `ExportsTab.spec.ts`, `exportMenus.spec.ts`, `sqlRange.spec.ts`, `useAppCommands.spec.ts`.
