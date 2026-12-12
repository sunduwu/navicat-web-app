# Phase 7A — Export (design)

Date: 2026-12-12. Status: approved. Branch: `phase7a-export`
(from `main` at 06d087c, after the Phase 6B merge).

## Intent

Phase 7 of the CLAUDE.md roadmap is Import and Export (§10). It is split in
two: 7A is export, 7B is import. 7A lets a user take complete data out of a
database, in the format they need, without keeping the browser waiting.

Today the browser turns the rows it has already loaded into CSV or JSON: one
page of a table, or a query result up to its row limit. A whole table cannot be
exported. The app has no background jobs yet; 7A adds the first, and 7B and the
Phase 9 backups build on it.

## Decisions made with the user

1. Phase 7 is split; export first.
2. **Every server export runs in the background (choice "A").**
3. Proposed in the same message, with no objection: only the owner can download;
   files are deleted after 24 hours; the connection is always read-only; a query
   export runs the SQL again, one statement per export; several tables give one
   ZIP with a file per table, or one `.sql` file.

Points marked *(my call)* were not discussed. The user can override any of them.

## Approaches

| | How | Trade-off |
|---|---|---|
| **A. Background job (picked)** | The request queues a job. A worker writes the file. The browser shows progress, then a download link. | Needs a running queue worker. One code path, real progress, cancel, and no half files. |
| B. Streamed download | The request writes rows straight to the browser. | No worker and no stored file, but no progress, a silent short file on failure, and the single-process dev server is blocked. |
| C. Hybrid | Small exports as B, large ones as A. | Two paths to test, and row estimates are too inaccurate to choose by. |

The existing browser export of loaded rows stays as it is. It is the quick way
that needs no worker.

## Goals

- **Sources**
  - one table or view, with the data tab's current filter, search and sort,
    and a choice of columns;
  - the selected rows of a data tab, found again by their row key;
  - several tables of one database or schema;
  - the full result of one SQL statement.
- **Formats:** CSV, TXT, JSON, XML, SQL, XLSX.
- **Engines:** MySQL, MariaDB, PostgreSQL, SQLite.
- Constant memory, whatever the number of rows.
- Progress, cancel, download, delete, and a list of recent exports.
- A clear message when no worker is running.

## Non-goals

- Import (7B). Backup of a whole database with views, routines and triggers,
  and schedules (Phase 9): a SQL export covers tables only.
- Saved export profiles, sending files to other storage or by email, and
  encrypted ZIP files.
- Creating tables from a query result, or converting DDL between engines.

## Anti-goals

- A file that is incomplete or changed without the user being told. A value that
  a format cannot hold fails the export or is counted in a warning; it is never
  cut silently.
- Any way to write to the user's database through an export.
- Changing `php.ini`.

## Formats

| Format | Content | Options |
|---|---|---|
| CSV | RFC 4180, CRLF | delimiter `,` `;` tab `\|`; header; NULL text (default empty); encoding; formula protection |
| TXT | Tab-separated; tab, line breaks and `\` written as `\t` `\n` `\r` `\\`; NULL as `\N` | header; encoding |
| JSON | UTF-8; an array of objects, or one object per line | layout |
| XML | `<rows><row><field name="…">`; NULL as `xsi:nil="true"`; text XML cannot hold is base64 with `encoding="base64"` | none |
| SQL | UTF-8 `INSERT` statements, 100 rows each, in the source engine's syntax | structure and data, data only, or structure only; `DROP TABLE IF EXISTS` |
| XLSX | One sheet per 1,048,575 rows, plus a header | header |

- **Encodings** for CSV and TXT: UTF-8 (default), UTF-8 with BOM, UTF-16LE,
  Windows-1252. A character the encoding lacks becomes `?`, and the export ends
  with a warning that says how many.
- **Formula protection** *(my call)*: on by default for CSV, as in the browser
  export. Text that starts with `=`, `+`, `-`, `@`, tab or CR gets a leading `'`.
  Numbers, including negative ones, are not touched. The dialog says that this
  changes the text and can be turned off, for example for a later import.
- **Binary values** are written whole: `0x…` in CSV, TXT, JSON and XLSX, base64 in
  XML, and the engine's own literal in SQL.
- **Duplicate column names** in a query result get `_2`, `_3`, as today.
- **XLSX values:** text is always written as text, so `=…` is never a formula.
  Integers of more than 15 digits and decimals stay text, because Excel would round
  them. Dates are text as the server sent them. A value over Excel's limit of
  32,767 characters fails the export with a message naming the row and column.
- **XLSX library:** `openspout/openspout` ^4.28 (MIT). It writes row by row, and
  4.28 is the newest line that supports PHP 8.2. It needs `ext-zip`, as does the ZIP of
  several tables.

### SQL details

- **Structure is the engine's own, not the table designer's model**, which cannot
  hold everything:
  - MySQL and MariaDB: `SHOW CREATE TABLE`;
  - SQLite: the statements in `sqlite_master` for the table and its indexes;
  - PostgreSQL has no such statement: it is built from `format_type`,
    `pg_get_expr`, `pg_get_constraintdef` and `pg_get_indexdef`, with owned
    sequences and comments.
- **Left out, with a warning** in the dialog's result and a comment in the file:
  triggers on every engine, and on PostgreSQL partitions, inheritance, row-level
  security, privileges and custom types that a column uses.
- **Order:** drops, tables, data, then indexes and foreign keys on PostgreSQL.
  MySQL, MariaDB and SQLite files turn foreign key checks off at the start and
  restore them at the end.
- Generated columns are not in the `INSERT`s. PostgreSQL identity columns use
  `OVERRIDING SYSTEM VALUE`, and sequences are set to the source's value.
- MySQL files set `utf8mb4` and a known `sql_mode`, so string escapes read the same
  on restore.
- Views give data only. A query result gives data only, and the user types the
  table name for the `INSERT`s.

## Reading the rows

- **New optional driver contract**, `RowExportInterface`, with
  `DriverFeature::DataExport`: open a read-only snapshot, stream the raw rows of a
  table request or a SQL statement, write a value as a literal, and return the
  structure statements. `executeQuery()` cannot be reused: it caps rows and keeps only
  256 bytes of binary values.
- **One cursor, not pages.** MySQL and MariaDB use the unbuffered result;
  PostgreSQL a server-side cursor with `FETCH` in batches; SQLite steps through.
- **One read-only transaction per export.** PostgreSQL and SQLite tables, and
  InnoDB tables on MySQL and MariaDB, therefore all come from the same moment. Other
  MySQL storage engines have no snapshot. The read-only mode is enforced by the engine.
- **Statements from the user** go through `SqlSplitter`; anything but exactly one
  statement is refused. The server prepares it as one command and runs it
  read-only. A statement that returns no rows fails with a clear message. Nothing from
  earlier statements in the script (`SET`, temporary tables) applies, and the dialog
  says so.
- **Time limit:** one hour for the whole export by default, checked by the job and given
  to the engine where it has a statement timeout. The 600-second cap for
  interactive queries does not apply.

## The job

- **Table `data_exports`:** owner, connection, name, format, source and options,
  status, progress (tables, rows, bytes), estimated rows, warnings, error, file
  name, heartbeat, finish and expiry times. The public id is a UUID. Source and
  options can hold SQL and filter values, so they are encrypted and cleared when the
  export ends.
- **Statuses:** `queued`, `running`, `completed`, `failed`, `cancelled`, `expired`.
- **The queue payload holds only the export's id.** The worker loads everything
  again and checks again that the user is active, still owns the connection, and still
  has the permissions. Deleting a connection cancels its exports.
- **A job runs once.** The worker claims it with a conditional update from `queued`
  to `running`, so a second delivery does nothing. Exports use their own queue
  connection, whose `retry_after` is longer than the time limit. There is no automatic
  retry: the user starts again.
- **Crashes:** a running export updates its heartbeat at least every 5 seconds while
  rows flow. One with no heartbeat for the statement's allowed time plus a margin is
  marked failed ("the worker stopped") and its file is removed.
  Listing the exports and the worker's clean-up both make this check.
- **Cancel** sets a flag the worker reads about once a second. Before the first row
  arrives the worker is waiting on the server, so cancel also interrupts the statement with
  the existing `cancelSession()`. SQLite has no such call and stops at the next row.
- **Progress** is written at most once a second. The total is the server's estimate,
  shown with "~". When there is none (filters, queries), only rows written are shown.
- **Limits** (configurable) *(my call)*: 3 queued or running exports per user, 200 tables
  per export, 2 GB per file, and 500 MB of disk kept free. Passing one fails the export
  with that reason.

### The worker

```
php -d extension=pdo_pgsql -d extension=zip artisan queue:work exports --queue=exports --tries=1 --timeout=0
```

- The `-d` switches are only needed where `php.ini` does not load the extensions.
  Windows PHP has no `pcntl`, so the job enforces its own time limit.
- **Is a worker there?** The worker records a heartbeat with the extensions it has loaded,
  each time it looks for a job and while a job runs. The API returns
  `online`, `busy` or `offline`. XLSX and ZIP are marked unavailable, with the reason, if
  an online worker lacks `zip`; the same goes for a missing database driver.
- With no worker, an export can still be queued. Its row says "Waiting: no export
  worker is running", with a pointer to the docs. It starts when one does.
- The docs get a Supervisor example and the Windows command.

## Files

- A separate private disk, `storage/app/exports`, which is never served. File names on
  disk are random; the download name comes from the table or query tab, cleaned.
- Written to a `.part` name and renamed when complete, so an incomplete file can never be
  downloaded.
- **Download** is an authenticated request by the owner, who must still have
  `data.export`. It is sent as an attachment with `nosniff` and `no-store`.
- **Kept for 24 hours** (configurable), then deleted. The worker cleans up before each
  job, an expired file is refused whether or not it is still on disk, and
  `exports:prune` does the same from the scheduler.
- Files are not encrypted on disk. The docs say so and recommend an encrypted volume.

## Permissions and audit

- All exports need `data.export` and the connection's `use` policy. A query export also
  needs `sql.execute`. Structure in a SQL export needs `structure.view`, which every
  user of a connection has.
- **Audit:** `export.create`, `export.finish`, `export.cancel`, `export.download` and
  `export.delete`, with connection, source kind, table names, format, rows, bytes,
  status and duration. The SQL is recorded as a SHA-256; filter values are not recorded.
- Error messages go through the existing sanitizer before they are stored.

## API

All under the `web` group with the existing middleware. Another user's export is a 404.

| Request | Purpose |
|---|---|
| `POST /api/connections/{connection}/exports` | Validate and queue |
| `GET /api/exports` | The user's recent exports and the worker's state |
| `POST /api/exports/{export}/cancel` | Cancel |
| `GET /api/exports/{export}/download` | The file |
| `DELETE /api/exports/{export}` | Remove a finished export and its file |

Creating is limited to 20 per minute per user. Tables and columns are checked against
live metadata before queueing, and by the driver when the job runs.

## Interface

- **Export dialog:** what is exported, format, columns, and that format's options.
  ```
  Export — shop.orders
  Rows     (•) All rows   ( ) Current filter   ( ) 12 selected rows
  Format   [ CSV ▾ ]      Encoding [ UTF-8 ▾ ]   Delimiter [ , ▾ ]
  Columns  [x] id  [x] customer  [ ] notes …           All | None
  [x] Header row   [x] Protect from spreadsheet formulas
                                        [Cancel]  [Start Export]
  ```
- **Exports tab**, opened by Start Export and from the Tools menu:
  ```
  orders.csv      Running     420,000 of ~1,250,000 rows   38 MB   [Cancel]
  shop.zip        Completed   8 tables, 91,204 rows         4 MB   [Download] [Delete]
  report.xlsx     Failed      Row 812, "notes": too long for Excel [Delete]
  ```
  It refreshes every 2 seconds while something is queued or running and the tab is
  visible. When an export ends, a message appears in the output panel.
- **Where it starts:**
  - explorer: "Export…" on a table or view; "Export Tables…" on a database, schema or
    Tables group, with a checklist;
  - data tab: the Export menu keeps "This page" and "Selected rows" (browser) and gains
    "All rows…" and "More formats…";
  - query result: the same, with "Full result…", for a statement that gave rows;
  - the Export Wizard button in the toolbar and menu, unavailable until now, opens the
    dialog for the object or database selected in the explorer.
- Selected rows are at most one page of the data tab (5,000). They need a row key. Without one the server option is disabled with the
  reason; the browser export still works. Pending edits are never part of an export.
- Without `data.export`, the entries are disabled with the usual hint.

## Code layout

- `app/Contracts/Database/RowExportInterface.php`; one `*RowExport` trait per driver.
- `app/Services/Export/`: `ExportService` (validate, queue, cancel, delete),
  `ExportRunner` (the work of one job), `ExportWorkerMonitor`, `ExportStorage`.
- `app/Services/Export/Writers/`: `RowWriter` and one class per format. Writers know
  nothing about databases; the SQL writer is given the driver's literal function.
- `app/Jobs/RunExport.php`: thin, calls `ExportRunner`.
- `resources/js/components/export/`, `tabs/ExportsTab.vue`, `services/exports.ts`,
  `stores/exports.ts`.

## Testing

- **Unit:** every writer, on NULL, empty text, quotes, line breaks, non-ASCII, binary,
  huge integers, decimals, formula text, duplicate names and unsupported characters;
  files are read back with an independent reader.
- **Feature:** permissions, ownership (404), limits, double delivery, cancel while queued and
  running, crash recovery, expiry, worker offline, revoked access between queue and run, no
  SQL or credentials in responses, jobs table or audit log.
- **Integration**, on MariaDB, PostgreSQL 18 and SQLite, `dbstudio_it_*` only:
  - more rows than any cap, with the memory peak measured;
  - a SQL export restored into a second scratch database and compared;
  - write attempts through a query export refused, multi-statement text included;
  - cancel of a slow statement.
- **Vitest:** dialog, exports tab, menus.
- **Browser:** each source once, each format opened, cancel, and no worker running.

## Known limits to document

- MySQL 8 stays unverified; XLSX files are checked with a library, not Excel itself.
- A long export holds a read transaction open. On SQLite it can delay writers; on
  PostgreSQL and InnoDB it delays the cleanup of old row versions.
- A query export runs the statement again, so its rows can differ from those on screen.
- On the single-process dev server, a large download blocks other requests.

## Left to the builder

Class names not given above, batch sizes, exact wording, icons and layout within the
existing components.
