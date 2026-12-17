# Phase 7B — Import (design)

Date: 2026-12-13. Status: approved. Branch: `phase7b-import`
(from `main` at 1234254, after the Phase 7A merge).

## Intent

Phase 7B completes Phase 7 of the CLAUDE.md roadmap (§10). A user takes a file they were
given, or one exported in 7A, and puts its rows in a table without writing SQL, knowing
before and after exactly what happened to each row.

## Decisions made with the user

1. Phase 7 is split; import is the second half.
2. **What happens to a bad row is chosen for each import (choice "C").** "All or nothing"
   is the default; "skip bad rows" is the alternative.
3. Proposed in the same message, with no objection: the browser sends the file in pieces;
   the *Import data* permission stays with Database Administrators and up; an SQL file also
   needs *Execute SQL*, *Modify records* and *Modify schemas*, and stops at its first error.

Points marked *(my call)* were not discussed. The user can override any of them.

## Approaches

| | How | Trade-off |
|---|---|---|
| A. All or nothing | One bad row and nothing is imported. | Safe; one bad row blocks a large file. |
| B. Skip bad rows | Good rows go in, bad ones are listed. | Handles dirty files; the data is incomplete. |
| **C. Choose per import (picked)** | A is the default, B a choice in the wizard. | Both are the same code with a different ending. |

## Goals

- **Formats:** CSV, TXT, JSON, XML, XLSX into one table; SQL files as scripts.
- **Engines:** MySQL, MariaDB, PostgreSQL, SQLite.
- **Target:** an existing table, or a new one whose columns are detected from the file.
- Preview, column mapping, type detection, NULL handling, duplicate handling.
- Progress, cancel, and a report that names the line, column and reason of bad rows.
- Constant memory, whatever the size of the file.
- Every file that 7A writes can be imported again with its values unchanged.

## Non-goals

- Several tables from one file or ZIP (except an SQL file), saved import profiles,
  schedules, importing from a URL or a server path.
- Emptying the table first: the user truncates it in the explorer, where that is
  confirmed.
- Converting SQL between engines. `psql` commands (`\connect`) and `COPY … FROM stdin`.

## Anti-goals

- A value changed or cut without the user being told.
- "Completed" for an import that lost rows without saying how many.
- Changing `php.ini`.

## The file

- **Upload in pieces** of 4 MB, because PHP here accepts 40 MB per request. The server
  appends each piece only at the offset it expects, so a repeated or lost piece cannot
  damage the file. Maximum 1 GB, configurable *(my call)*.
- A private disk, `storage/app/imports`, never served, with random names. The user's file
  name is only text to show. The format is the user's choice, suggested from the
  extension, and the content must parse as it.
- **Deleted when the import ends**, and after 24 hours when it was never started. The same
  clean-up as exports.
- **The worker reads the file, also for the preview** *(my call)*. The web server's PHP has
  no `zip` here, so it cannot open XLSX, and a hostile file then never reaches a web
  request. Without a worker the wizard says so, as exports do. The existing export worker
  and its command are used; the docs recommend two workers, so that a preview does not wait
  for a long job.
- **Hostile files:** no DTD, external entity or network access in XML; a limit on the
  unpacked size of an XLSX, on the size of one row (16 MB) and on columns (1,000).

## Reading each format

| Format | Accepted | Options |
|---|---|---|
| CSV | RFC 4180, LF or CRLF | delimiter, header row, encoding, NULL text, undo formula protection |
| TXT | 7A's tab-separated form with its escapes and `\N` | header row, encoding |
| JSON | an array of objects, or one object per line | none |
| XML | 7A's form; or any file whose root's children are the rows and whose grandchildren or attributes are the fields | none |
| XLSX | one sheet, stored values of formulas, dates as ISO text | sheet, header row |

- **Encodings:** UTF-8 (with or without BOM), UTF-16LE, Windows-1252. Invalid bytes are a
  bad row, never replaced silently.
- **NULL:** in CSV an *unquoted* field equal to the NULL text (default: empty) is NULL; a
  quoted one is text. JSON `null` and `xsi:nil` are NULL. A missing JSON or XML field uses
  the column's default.
- **Numbers are taken as written.** Digits of large integers and decimals are kept in
  JSON; they never pass through a PHP float.
- **Formula protection** adds a `'` in 7A's CSV. An option removes it, off by default.
- A CSV row with more or fewer fields than the header is a bad row.

## Detection and mapping

- The worker reads the first 1,000 rows and returns the fields, a guessed type for each,
  and 50 rows for the preview. Types: integer, decimal, boolean, date, date and time, text.
  Text such as `00123` stays text.
- **Existing table:** fields are matched to columns by name, ignoring case. The user
  changes or skips any. Columns left out take their default. A `NOT NULL` column without a
  default that has no field blocks Start, with the reason. Generated columns cannot be
  chosen.
- **New table:** the guessed columns can be renamed and retyped, and one can be the
  primary key. The DDL comes from the table designer's planner (6A) and is shown before
  Start. It needs *Modify schemas*. If the import ends without rows being kept, the
  worker drops the table it created itself.
- **Dates:** ISO by default, or day first, or month first. A date that does not fit is a
  bad row.
- **Binary columns** accept `0x…` as 7A writes it, and base64 where XML marks it.

## Writing the rows

- **New optional driver contract**, `RowImportInterface`, with `DriverFeature::DataImport`:
  prepare the session, insert a batch, undo a batch. Batches of up to 500 rows and 512 KB,
  with bound values.
- **One transaction for the whole import, in both modes** *(my call)*. So a cancel, a
  crash or a lost connection leaves nothing behind, and "skip" differs only in committing
  despite bad rows.
- **Finding bad rows:** each batch has a savepoint. When it fails, it is undone and its
  rows are tried one by one.
  - *All or nothing* goes on to the end to list bad rows, stops at 100, then rolls back.
  - *Skip bad rows* commits the good ones, unless more than 1,000 rows are bad
    (the user can change the number): then it rolls back.
- **Strict values:** MySQL and MariaDB run in strict mode, so a value that is too long or
  out of range is an error and not cut. SQLite accepts any text in a number column; the
  import treats it as a bad row.
- **Engines that cannot roll back:** MySQL tables that are not InnoDB. The wizard says
  before Start that rows stay after a failure and asks for a tick.
- **Duplicates**, when all columns of the primary key or a unique key are mapped:
  - *Report as bad row* (default);
  - *Keep the existing row*;
  - *Update the existing row* with the mapped columns.

  MySQL and MariaDB decide by any unique key of the table, not only the chosen one; the
  wizard says so. `INSERT IGNORE` is not used: it hides other errors.
- **PostgreSQL sequences** move past imported ids, and never back, so the next insert by an
  application works.
- Triggers and foreign keys apply as usual.

## SQL files

- Read and run statement by statement on one connection, with the query tab's rules for
  where a statement ends (quotes, `DELIMITER`, routine bodies). The whole file is never in
  memory; one statement may have 16 MB.
- **Stops at the first error** and reports the statement's number, line, start of its text
  and the server's message. An open transaction is rolled back. Earlier statements may
  stay: the wizard says this before Start.
- The file's own `BEGIN` and `COMMIT` are respected; nothing is wrapped around it.
- `ATTACH` and `VACUUM INTO` on SQLite and `LOAD DATA LOCAL` on MySQL stay refused, as in
  the query tab. `COPY … FROM stdin` and `psql` commands give a message that says so.
- Passwords in statements are redacted from messages, as in the query history.

## The job

- **Table `data_imports`**, like `data_exports`: owner, connection, target, format,
  options, status, progress, counts (inserted, updated, kept, bad), bad rows, error, file,
  heartbeat and times. Options, samples and bad rows hold user data: encrypted, and the
  samples cleared at the end.
- **Statuses:** `uploading`, `inspecting`, `ready`, `queued`, `running`, `completed`,
  `failed`, `cancelled`.
- From 7A, unchanged in meaning: the payload holds only an id; access is checked again by
  the worker; a job is claimed once and never repeated; heartbeat and stalled jobs; cancel
  that interrupts a slow statement; one hour by default; changing the connection's server
  or deleting it cancels its imports. Code that both need is shared, not copied.
- The table's structure is compared again at the start. If a mapped column changed since
  the wizard, the import fails before writing.
- **Progress** is bytes of the file read, so it has a real percentage; XLSX shows rows.
- **Limits** *(my call)*: 3 unfinished imports per user, plus 500 MB of disk kept free.

## Report

- Counts, duration, and the first 1,000 bad rows with line, column and reason.
- **Download rejected rows:** a CSV of them with the reason as the last column, to correct
  and import again. Kept for 24 hours.

## Permissions and audit

- Importing rows needs `data.import`, `records.modify` and the connection's `use` policy.
  A new table also needs `schema.modify`; an SQL file needs that and `sql.execute`.
- **Audit:** `import.create`, `import.finish`, `import.cancel`, `import.delete`, with
  connection, table, format, size, counts, status and, for SQL, the file's SHA-256. Never
  values, file content or SQL.

## API

Another user's import is a 404.

| Request | Purpose |
|---|---|
| `POST /api/connections/{connection}/imports` | Begin: name, size, format, target |
| `PUT /api/imports/{import}/file?offset=` | One piece of the file |
| `POST /api/imports/{import}/inspect` | Read it with these options |
| `GET /api/imports/{import}` | State, fields, preview, report |
| `POST /api/imports/{import}/start` | Mapping and choices; queue it |
| `GET /api/imports` | Recent imports and the worker's state |
| `POST /api/imports/{import}/cancel`, `DELETE /api/imports/{import}` | End, remove |
| `GET /api/imports/{import}/rejected` | The rejected rows |

## Interface

```
Import — shop.customers                                  1 File  2 Preview  3 Columns  4 Options
 File    customers.csv   12 MB   ██████████░░ 84%
 Format  [ CSV ▾ ]  Delimiter [ , ▾ ]  Encoding [ UTF-8 ▾ ]  [x] Header row   NULL text [      ]

 File field      Type       Table column            Sample
 id              integer    [ id        ▾ ] key     1
 full name       text       [ name      ▾ ]         José
 joined          date       [ — skip —  ▾ ]         2024-02-29

 Duplicates  (•) Report  ( ) Keep existing  ( ) Update existing
 Bad rows    (•) Import nothing  ( ) Skip them, up to [1000]
                                                        [Cancel]  [Back]  [Start Import]
```

- **Starts from** the explorer ("Import…" on a table; "Import into New Table…" and "Run SQL
  File…" on a database, schema or Tables group), the data tab, and the Import Wizard button
  that is unavailable today.
- **Imports tab**, next to Exports: progress, counts, report, rejected rows, cancel and
  delete. When an import ends, a message appears, open data tabs of that table offer a
  refresh and the explorer reloads what changed.
- Without `data.import` the entries are disabled with the usual hint.
- Closing the page during the upload stops it; after Start the page can be closed.

## Testing

- **Unit:** every reader, on quotes, line breaks in values, NULL against empty, BOM,
  encodings, broken bytes, large numbers, truncated files, hostile XML and XLSX; type
  detection; the streaming splitter against the existing one on the same scripts, cut at
  every position.
- **Feature:** permissions, ownership, upload offsets, limits, double delivery, cancel,
  crash, changed table, changed connection, no values in responses of others, jobs or audit.
- **Integration** on MariaDB, PostgreSQL 18 and SQLite, `dbstudio_it_*` only: 7A's files of
  every format imported back and compared; both modes; the three duplicate choices;
  non-InnoDB; sequences; a large file with measured memory; SQL files of 7A and one written
  by `mysqldump`.
- **Vitest:** wizard, imports tab, menus. **Browser:** each format once, bad rows, cancel,
  no worker.

## Known limits to document

- MySQL 8 stays unverified; XLSX files come from a library, not from Excel itself.
- One transaction: a large import holds locks on the table until it ends, and other
  writers may wait. On SQLite they all do.
- A file that fills a table referenced by itself needs parents before children.

## Left to the builder

Class names not given above, the parsers' internals, exact wording, and layout within the
existing components. No new dependency is planned: `openspout` reads XLSX too.
