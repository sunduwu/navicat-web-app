# Phase 7B — Import

Rows from a CSV, TXT, JSON, XML or Excel (XLSX) file go into an existing table or a new one, and an SQL file is run statement by statement. The file is uploaded in pieces, read by a background worker, and written in one transaction, so a file of any size up to the limit works without a long web request.

## The worker

Imports use the worker of exports ([docs/phase-7a-export.md](phase-7a-export.md#starting-the-worker)):

```powershell
php -d extension=pdo_pgsql -d extension=zip artisan queue:work exports --queue=exports --tries=1 --timeout=0
```

- **The worker reads the file, also for the preview.** Without a worker, the wizard says so and waits at the preview. The web server never opens an uploaded file, so it needs no `zip`.
- **Run two workers** where people import and export at the same time: a preview then does not wait behind a long job. With Supervisor, `numprocs=2` (see 7A).
- **Disk.** The web server and the worker share `storage/app/imports`. It is private: files have random names and are never served.

## What the user sees

- **Where it starts.**
  - Explorer: **Import…** on a table; **Import into New Table…** and **Run SQL File…** on a database (MySQL, MariaDB, SQLite), a schema (PostgreSQL) or a Tables group.
  - Data tab: **Import** in the toolbar.
  - **Import Wizard** in the toolbar and the Tools menu imports into what is selected in the explorer: a table, or a new table in a database or schema.
  - Each entry is disabled, with the missing permission named, when the user may not use it.
- **Wizard.**
  1. **File.** The format is suggested from the extension (`.csv`, `.tsv`/`.txt`, `.json`/`.jsonl`/`.ndjson`, `.xml`, `.xlsx`, `.sql`) and can be changed. **Upload** sends the file in 4 MB pieces; a lost piece is sent again from where the server says the file ends (three tries). Closing the page or the wizard stops the upload and deletes the file.
  2. **Preview.** The worker reads the first 1,000 records and shows 50, with a guessed type for each field: integer, decimal, boolean, date, date and time, text. Changing an option reads the file again. A file that cannot be read with the options shows why, and the options can be corrected.
  3. **Columns.** Existing table: each field goes to the column with the same name, ignoring case, spaces, `_` and `-`; any field can go elsewhere or be skipped. Columns without a field take their default. A `NOT NULL` column without a default and without a field blocks Next, and is named. Computed (generated) columns cannot be chosen. New table: the name (from the file name), and for each field whether it is imported, its column name and type (guessed for the engine), and whether it is in the primary key. The SQL that creates the table is shown, made by the table designer's planner; Start waits until the SQL shown is the one for the current choices.
  4. **Options.** Rows already in the table, bad rows, and the order of dates in the file.
  - An SQL file has one page after the upload: what running it does, and its first statements.
- **Imports tab** (Tools ▸ Imports): progress in percent of the file (rows read for XLSX), counts, warnings, errors, **Bad Rows** (position, column, reason), **Rejected Rows** (download), Cancel and Delete. When an import completes, a message appears, open data tabs of that table offer **Refresh**, and the explorer reloads the tables of that database or schema. After **Start** the page can be closed.

## Formats

| Format | Accepted | Options |
|---|---|---|
| CSV | RFC 4180, LF or CRLF | Delimiter, header row, encoding, text for NULL, undo formula protection |
| TXT | 7A's tab-separated form, with `\t` `\n` `\r` `\\` and `\N` for NULL | Header row, encoding |
| JSON | An array of objects, or one object per line | — |
| XML | 7A's `<rows><row><field name="…">`, or any file whose root's children are the rows and whose grandchildren or attributes are the fields | — |
| XLSX | One sheet; stored values of formulas; dates as ISO text | Sheet, header row |

- **Encodings** (CSV, TXT): UTF-8 with or without BOM, UTF-16LE, Windows-1252. Invalid bytes make the record a bad row; nothing is replaced silently.
- **NULL.** In CSV an *unquoted* field equal to the text for NULL (empty by default) is NULL, a quoted one is text. JSON `null` and XML `xsi:nil="true"` are NULL. An empty XLSX cell is NULL. A field missing from a JSON or XML record takes the column's default.
- **Numbers are taken as written.** Large integers and decimals keep every digit; they never pass through a floating-point number. `00123` stays text in the guess.
- **Undo formula protection** (CSV, off by default) removes the `'` that 7A's CSV adds before `=`, `+`, `-`, `@`, tab and CR. Turn it on for a file exported with protection.
- A CSV record with more or fewer fields than the header is a bad row.
- **Dates:** year-month-day by default, or day/month/year, or month/day/year. A value that is not a date in that order is a bad row.
- **Binary columns** take `0x…` as 7A writes it, and base64 where XML marks it.

## Writing the rows

- **One transaction for the whole import.** A cancel, a crash or a lost connection leaves nothing behind.
- **Bad rows** (a value that does not fit, a duplicate, a constraint):
  - *Import nothing* (default): the import reads on to list the bad rows, stops after 100, and rolls back.
  - *Skip them, up to N* (default 1,000, at most 100,000): the good rows are committed, unless more than N rows are bad: then nothing is.
  - Either way the first 1,000 bad rows are listed, and **Rejected Rows** downloads them as CSV, with the reason in the last column `import_error`, to correct and import again. It is kept for 24 hours.
- **Strict values.** MySQL and MariaDB run in strict mode: a value that is too long or out of range is a bad row, never cut. SQLite takes any text in a number column; the import treats it as a bad row. A time given for a date column, and a time zone given for a column without one (anything but PostgreSQL's `timestamp with time zone`), are bad rows, because the servers would drop them without an error.
- **Rows already in the table**, offered when every column of the primary key or a unique key has a field:
  - *Report as a bad row* (default); *Keep the existing row*; *Update the existing row* with the mapped columns.
  - MySQL and MariaDB find the existing row by any unique key of the table, not only the one chosen; the wizard says so. `INSERT IGNORE` is not used: it would hide other errors.
- **Tables that cannot roll back** (MySQL and MariaDB tables that are not InnoDB): the wizard says that written rows stay after a failure and asks for a tick. With *Import nothing*, writing stops at the first bad row (the rest of the file is only checked), and the report counts the rows written before it, which stay. A server error or too many skipped bad rows also reports the rows that stay.
- **New table.** It is created when the import starts, through the table designer's planner (audited as `schema.change`). If the import ends without rows, the worker drops the table it created, and the message says so.
- **PostgreSQL sequences** are moved past imported ids, never back.
- Triggers and foreign keys apply as usual.
- The table's structure is compared again at the start: if it changed since the preview, the import fails before writing (`table_changed`).

## SQL files

- Statements are read and run one at a time on one connection, with the query tab's rules for where a statement ends (quotes, comments, `DELIMITER`, routine bodies, dollar quotes). The whole file is never in memory; one statement may have 16 MB.
- **Stops at the first error** and reports the statement's number, line, start of its text and the server's message. Statements before it stay done; a transaction the file left open is rolled back.
- The file's own `BEGIN` and `COMMIT` are respected; nothing is wrapped around it.
- `ATTACH` and `VACUUM INTO` on SQLite and `LOAD DATA LOCAL` on MySQL are refused, as in the query tab. `COPY … FROM stdin` and `psql` backslash commands are refused with a message: use `pg_dump --inserts`.
- Passwords in statements are redacted from messages.
- A file from `mysqldump` (with `--routines --triggers`) and 7A's SQL files are tested.

## API

Every endpoint needs `data.import`. Another user's import is a 404.

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/connections/{connection}/imports` | Begin: `name`, `size`, `format`, `target {database, schema, table}` |
| PUT | `/api/imports/{import}/file?offset=N` | One piece of the file, as the raw body, at the offset the server expects |
| POST | `/api/imports/{import}/inspect` | Read the file with these options (worker) |
| GET | `/api/imports/{import}` | The import, with what was read and its bad rows |
| POST | `/api/imports/{import}/start` | The choices; `{}` for an SQL file |
| GET | `/api/imports` | The newest 50, without values, and the worker's state |
| POST | `/api/imports/{import}/cancel` | Cancel |
| GET | `/api/imports/{import}/rejected` | The rejected rows (CSV attachment) |
| DELETE | `/api/imports/{import}` | Remove a finished import and its files |

- Rows need `records.modify`; a new table also `schema.modify`; an SQL file `sql.execute` and `schema.modify`. The connection's `use` policy applies to each.
- **`422`:** `too_many_imports`, `file_too_large`, `upload_too_long`, `invalid_mapping`, `required_column`, `invalid_key`, `invalid_plan`, `no_rollback`, `import_unsupported`, or validation errors. **`413`:** `piece_too_large`. **`409`:** `upload_offset`, `upload_incomplete`, `busy`, `not_ready`, `not_uploading`, `already_finished`, `still_running`. **`410`:** `expired`. **`507`:** `disk_full`.
- Errors of a finished import: `bad_rows`, `time_limit`, `table_changed`, `table_not_found`, `statement_failed`, `statement_too_large`, `unsupported_statement`, `access_revoked`, `invalid_format`, `row_too_large`, `too_many_columns`, and others named in the message.

## Limits

| Variable | Default | Meaning |
|---|---|---|
| `DB_CONNECTIONS_IMPORT_MAX_PENDING` | 3 | Unfinished imports per user |
| `DB_CONNECTIONS_IMPORT_MAX_FILE_BYTES` | 1 GiB | Size of one file |
| `DB_CONNECTIONS_IMPORT_MAX_PIECE_BYTES` | 4 MiB | One upload piece; keep it under PHP's `post_max_size` |
| `DB_CONNECTIONS_IMPORT_MIN_FREE_BYTES` | 500 MiB | Disk space that must stay free |
| `DB_CONNECTIONS_IMPORT_TIMEOUT` | 3600 | Seconds one import may take |
| `DB_CONNECTIONS_IMPORT_RETENTION_HOURS` | 24 | Hours an unstarted upload and the rejected rows are kept |
| `DB_CONNECTIONS_IMPORT_REQUESTS` | 20 | Imports begun or read per user per minute |
| `DB_CONNECTIONS_IMPORT_PIECES` | 600 | Upload pieces per user per minute |

Fixed: 1,000 columns, 16 MB per record or statement, 10 MB per XML value, 2 GB for the unpacked content of an XLSX file.

## Security

- **Hostile files.** XML is read without DTDs, external entities or network access. XLSX is unpacked with a size limit. Records, values and columns are limited (above).
- The uploaded file is deleted when the import ends, and after 24 hours when it was never started. Rejected rows are deleted after 24 hours.
- Options, the preview and bad rows hold the user's data: they are encrypted in the application database, and the preview is cleared when the import ends. Values, file content and SQL never reach the job queue, the audit log or log files. Only the owner sees them, in API responses.
- The permissions and the connection's policy are checked again when the worker starts. Deleting a connection, or changing its engine, host, port, user or file, cancels its imports.
- **Audit.** `import.create`, `import.finish`, `import.cancel` and `import.delete` record the connection, table, format, size, counts, status and duration; for an SQL file its SHA-256.

## Performance

300,000 CSV rows (three columns, about 8 MB) were imported in about 9 seconds on MariaDB 10.4 and PostgreSQL 18, and 10 seconds on SQLite, with memory growing by about 12 MB. SQL files are split at about 2 MB a second, so a 1 GB file takes 8 to 15 minutes; raise `DB_CONNECTIONS_IMPORT_TIMEOUT` for more.

## Tests

`tests/Integration/Imports/` runs the whole path through the API and a real worker on MariaDB, PostgreSQL and SQLite: every format exported by 7A and imported back unchanged, an SQL export restored into a second database, 300,000 rows, and a `mysqldump` file with a trigger and a routine. The `mysqldump` test needs `DB_IT_MYSQLDUMP` (its path) in `.env.testing`, or `mysqldump` on the PATH; it is skipped otherwise.

## Known limits

- **MySQL 8 is unverified**, as in earlier phases. MariaDB 10.4, PostgreSQL 18 and SQLite were tested with real servers. XLSX files were made with a library, not with Excel itself.
- **One transaction:** a large import holds locks on the table until it ends, and other writers may wait. On SQLite they all do.
- A file that fills a table that refers to itself needs parent rows before child rows.
- On MySQL and MariaDB, *Keep the existing row* runs `BEFORE UPDATE` and `AFTER UPDATE` triggers for the kept rows.
- A worker that crashes after creating a new table can leave it, empty.
- An import that completed while the page was closed is not flagged in data tabs opened later (they read the rows anyway).
- Earlier statements of a failed SQL file stay done, unless they were in a transaction the file left open.
