# Phase 7A Export Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Users with `data.export` can export tables, views, selected rows, several
tables or a full query result to CSV, TXT, JSON, XML, SQL or XLSX in a background
job, and follow, cancel, download and delete their exports.

**Architecture:**
- `ExportService` validates a request and stores a `data_exports` row. The queued
  `RunExport` job carries only its id.
- `ExportRunner` (in the worker) claims the row, re-checks access, opens the connection,
  and pumps rows from the driver into a writer and a `.part` file.
- Drivers implement `RowExportInterface`: one read-only snapshot, a raw row stream, the
  engine's literals and table structure. Writers know nothing about databases.
- The browser polls `GET /api/exports`; a Pinia store feeds the dialog and Exports tab.

**Tech Stack:** Laravel 12 / PHP 8.2, PDO, database queue, openspout 4.28, PHPUnit 11,
Larastan level 8, Vue 3 + TS, Pinia, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-12-phase-7a-export-design.md`. Read it first.

## Global Constraints

- **Never commit unless the user asks.** Each task ends uncommitted. Never `git stash`.
- **Branch:** `phase7a-export`.
- Never print, log or commit credentials, or values from `.env` and `.env.testing`.
- Do not modify `php.ini`. Use `php -d extension=pdo_pgsql -d extension=zip …`.
- Tests and scratch work create and drop only `dbstudio_it_*` databases and files, and
  never database accounts.
- `declare(strict_types=1)`, PSR-12, constructor DI. Controllers hold no engine logic;
  drivers own all SQL; identifiers go through `quoteIdentifier()`, values are bound.
- Every value is written whole. What a format cannot hold fails the export or is counted
  in a warning.
- SQL text, filter values and credentials never reach the jobs table, audit log, log files
  or API responses.
- Limits, exactly: 3 pending exports per user, 200 tables, 5,000 selected rows,
  2 GB per file, 500 MB free disk, 3,600 s, 24 h retention, 20 creations per minute.
- Pint runs only on `app routes bootstrap/app.php config/database-connections.php tests`.
- MySQL 8 is unavailable and stays documented as unverified.

**Checks used below**
- `UNIT <path>` = `php -d extension=zip vendor/bin/phpunit <path>`
- `IT <filter>` = `php -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit --testsuite Integration --filter "<filter>"`
- `ALL` = full PHPUnit with both extensions, Larastan, Pint, `npx vitest run`, `npx vue-tsc --noEmit`.

## Review Focus

1. **A value changed on the way out:** floats through PHP's `precision`, decimals, 64-bit
   unsigned integers, `NULL` against `''`, a string that looks like a number. Expected:
   identical text to the server's. (Tasks 2, 5)
2. **The worker or connection dies mid-file.** Expected: status failed, no downloadable
   file, the user can start again. (Task 6)
3. **Access changes between queueing and running:** user deactivated, role lowered,
   connection edited or deleted. Expected: no data is read. (Task 6)
4. **Odd names:** tables with `/`, `..`, quotes, spaces or 31+ characters, in file names, ZIP
   entries, sheet names and SQL. Expected: a safe, distinct name. (Tasks 3, 6)
5. **A query export used to get around read-only mode:** several statements, `COMMIT;`,
   a procedure that writes. Expected: refused by the server. (Task 4)

---

### Task 1: Export record, limits and queue

**Files:**
- Create: `database/migrations/2026_12_12_000100_create_data_exports_table.php`,
  `app/Models/DataExport.php`, `database/factories/DataExportFactory.php`,
  `app/Enums/ExportFormat.php`, `app/Enums/ExportStatus.php`, `app/Enums/ExportSourceKind.php`,
  `app/Data/Export/ExportLimits.php`
- Modify: `config/database-connections.php` (key `exports`), `config/queue.php` (connection
  `exports`), `config/filesystems.php` (disk `exports`), `.env.example`,
  `app/Providers/DatabaseDriverServiceProvider.php` (bind `ExportLimits`)
- Test: `tests/Feature/Exports/DataExportModelTest.php`

**Interfaces — Produces:**
- `ExportFormat`: `csv|txt|json|xml|sql|xlsx`; `extension(): string`, `mime(): string`,
  `needsZip(): bool` (xlsx only).
- `ExportStatus`: `queued|running|completed|failed|cancelled|expired`; `isFinished(): bool`.
- `ExportSourceKind`: `table|rows|tables|query`.
- `DataExport` (UUID key, `HasUuids`): `user_id`, `connection_profile_id` (nullable, null on
  delete), `connection_name`, `name`, `format`, `source_kind`, `source` and `options`
  (`encrypted:array`, nullable), `status`, `cancel_requested` (bool), `session_id` (nullable),
  `tables_total`, `tables_done`, `rows_written`, `rows_estimate` (nullable), `bytes_written`,
  `warnings` (array), `error_code`, `error_message`, `file_path`, `heartbeat_at`, `started_at`,
  `finished_at`, `expires_at`, timestamps. `$hidden` = `source`, `options`, `session_id`,
  `file_path`. Scope `pending()` = queued or running.
- `DataExport::finish(ExportStatus $status, ?string $errorCode = null, ?string $message = null): void`
  sets status and `finished_at`, and nulls `source`, `options` and `session_id`.
- `ExportLimits` (readonly, `fromConfig(array): self`): `maxPending 3`, `maxTables 200`,
  `maxSelectedRows 5000`, `maxFileBytes 2147483648`, `minFreeBytes 524288000`,
  `timeoutSeconds 3600`, `retentionHours 24`, `requestsPerMinute 20`.

- [ ] **Step 1: Write failing tests**
  - `test_source_and_options_are_encrypted_at_rest`: create with source
    `['sql' => 'SELECT secret_marker']`; the raw `source` column does not contain
    `secret_marker`; the model returns the array.
  - `test_finishing_clears_source_options_and_session`.
  - `test_private_fields_are_not_serialized`: `toArray()` lacks the four hidden keys.
  - `test_queue_retry_outlasts_the_time_limit`:
    `config('queue.connections.exports.retry_after') > config('database-connections.exports.timeout_seconds')`.
  - `test_exports_disk_is_private`: the disk has no `serve` and no `url`.
- [ ] **Step 2:** `UNIT tests/Feature/Exports` → FAIL, class `DataExport` not found.
- [ ] **Step 3: Implement.** Queue connection: driver `env('EXPORT_QUEUE_DRIVER', 'database')`,
  same table as `database`, queue `exports`, `retry_after` = timeout + 600. Disk root
  `storage_path('app/exports')`, `throw` true.
- [ ] **Step 4:** Run again → PASS.

### Task 2: Row values and the text writers

**Files:**
- Create in `app/Services/Export/Writers/`: `RowWriter.php` (interface), `TextOutput.php`,
  `ValueText.php`, `CsvWriter.php`, `TxtWriter.php`, `JsonWriter.php`, `XmlWriter.php`
- Create in `app/Data/Database/Export/`: `ExportColumn.php`, `RawBytes.php`, `ExportRowStream.php`
- Create: `app/Exceptions/Export/ExportFailedException.php`, `app/Enums/ExportEncoding.php`
- Test: `tests/Unit/Export/Writers/{Csv,Txt,Json,Xml}WriterTest.php`, `ValueTextTest.php`

**Interfaces — Produces:**
- `ExportColumn(string $name, ?string $nativeType, bool $binary, bool $numeric)`.
- `RawBytes(string $bytes)`; a cell is `bool|int|float|string|RawBytes|null`.
- `ExportRowStream(list<ExportColumn> $columns, iterable<list<cell>> $rows)`.
- `RowWriter`: `open(string $path): void`, `startTable(string $name, list<ExportColumn> $columns): void`,
  `row(list<cell> $cells): void`, `endTable(): void`, `close(): void`, `abort(): void` (closes the
  handle, never throws), `bytesWritten(): int`, `warnings(): list<string>`.
- `ValueText::of(bool|int|float|string $v): string`. Floats use the shortest round-trip form
  (`json_encode` with `serialize_precision` -1), not a string cast. Booleans are `true`/`false`.
  `ValueText::hex(RawBytes): string` gives `0x` + upper-case hex.
- `ValueText::uniqueNames(list<string>): list<string>` suffixes `_2`, `_3`, skipping names
  already taken.
- `ExportEncoding`: `utf-8|utf-8-bom|utf-16le|windows-1252`.
- `ExportFailedException(string $code, string $message)`.

- [ ] **Step 1: Write failing tests** (expected file bytes, exact)
  - `ValueTextTest`: `0.1` → `0.1`, `1.0E+25` → `1.0e+25`, `123456789.12345679` unchanged,
    `'00012'` unchanged; names `[a, a, a_2]` → `[a, a_3, a_2]`.
  - CSV: header `id,name`; row `[1, 'A "B", c']` → `1,"A ""B"", c"`; line break in a value is
    quoted; lines end in CRLF; NULL → empty while `''` → `""`; with NULL text `\N`, `''` is
    empty; delimiter `;` quotes a value that holds `;`.
  - CSV protection on: `'=1+1'` → `"'=1+1"`, `'-5'` in a non-numeric column → `"'-5"`, `-5` and
    `'-5.20'` in a numeric column untouched. Off: `=1+1`.
  - Encoding: `é` in Windows-1252 is byte `E9`; `日` becomes `?` and `warnings()` holds
    "1 character could not be written in Windows-1252 and was replaced by “?”."; BOM bytes
    `EF BB BF`; UTF-16LE starts `FF FE`.
  - TXT: `"a\tb\\c\nd"` → `a\tb\\c\nd` as two-character escapes; NULL → `\N`.
  - JSON array output parses to the same rows; numbers stay numbers, numeric strings from
    decimal columns stay strings, `12345678901234567890` is a string; zero rows → `[]`; the lines
    layout has one object per line.
  - XML parses with `XMLReader`; NULL has `xsi:nil="true"`; `"\x01"` is written as base64 with
    `encoding="base64"`; `&<>"` survive.
- [ ] **Step 2:** `UNIT tests/Unit/Export` → FAIL, classes missing.
- [ ] **Step 3: Implement.** `TextOutput` owns the file handle (64 KB buffer), converts
  encodings and counts replacements. A short write throws `disk_write_failed`.
- [ ] **Step 4:** PASS.

### Task 3: XLSX writer

**Files:**
- Modify: `composer.json`, `composer.lock`
  (`php -d extension=zip C:/ProgramData/ComposerSetup/bin/composer.phar require openspout/openspout:^4.28`),
  and add `-d extension=zip` to the `test:all` and `test:integration` scripts
- Create: `app/Services/Export/Writers/XlsxWriter.php`, `app/Services/Export/SheetNames.php`,
  `app/Services/Export/FileNames.php`
- Test: `tests/Unit/Export/Writers/XlsxWriterTest.php`, `tests/Unit/Export/NamesTest.php`

**Interfaces — Produces:**
- `XlsxWriter(bool $header, string $tempDirectory, int $maxRowsPerSheet = 1048575)` implements
  `RowWriter`.
- `FileNames::safe(string $name): string` (no path parts, control or reserved characters; at
  most 100 characters; never empty) and `FileNames::unique(list<string>): list<string>`
  (case-insensitive). `SheetNames` does the same for Excel: at most 31 characters, none of
  `[]:*?/\`.

- [ ] **Step 1: Write failing tests** (read back with OpenSpout's reader and with
  `ZipArchive` + `SimpleXML` for cell types; skip when `zip` is missing)
  - `'=1+1'` is a string cell, never a formula;
  - `42` is numeric; `'1234567890123456'` and a decimal `'10.50'` are strings;
  - 5 rows with `maxRowsPerSheet: 2` give sheets `t`, `t (2)`, `t (3)`, each with the header;
  - a 32,768-character value throws `value_too_long`, message
    `Row 2, "notes": the value is longer than Excel allows (32,767 characters). Export to CSV instead.`;
  - names: `../../etc/passwd`, `a/b`, `CON`, `''`, two tables that differ only in case, and a
    40-character name all give safe, distinct names.
- [ ] **Step 2:** FAIL. **Step 3: Implement** with explicit `StringCell` and `NumericCell`,
  never `Cell::fromValue()`, which turns `=…` into a formula. **Step 4:** PASS.

### Task 4: Reading rows from the engines

**Files:**
- Create: `app/Contracts/Database/RowExportInterface.php`,
  `app/Data/Database/Export/TableStructure.php`, `app/Drivers/Pdo/PdoRowExport.php`,
  `app/Drivers/{MySQL/MySql,PostgreSQL/PostgreSql,SQLite/Sqlite}RowExport.php` (traits)
- Modify: the three drivers, `app/Enums/DriverFeature.php` (`DataExport = 'data_export'`),
  `app/Drivers/Pdo/AbstractPdoDriver.php` (share the SELECT building of `getTableData()`),
  `tests/Fixtures/Drivers/FakeDriver.php`
- Test: `tests/Integration/Drivers/RowExportIntegration.php` (trait used by the four driver tests)

**Interfaces — Produces** (`RowExportInterface`):
```php
public function beginExport(int $timeoutSeconds): void;   // one read-only snapshot
public function endExport(): void;                        // rolls back; never throws
/** @param list<array<string, scalar>> $keys Only these rows; [] = all that match. */
public function streamTable(TableReference $table, TableDataRequest $request, array $keys = []): ExportRowStream;
public function streamQuery(string $sql): ExportRowStream;
public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string;
public function tableStructure(TableReference $table): TableStructure;   // Task 5
/** @return array{header: list<string>, footer: list<string>} */
public function exportScriptFrame(): array;                              // Task 5
```
- `TableStructure(list<string> $create, list<string> $afterData, list<string> $omitted,
  list<string> $insertColumns, bool $overridingSystemValue)`.
- `FakeDriver::$exportStreams` (by table name or SQL) and `$exportLog`.

**Engine decisions**
- Snapshot: MySQL/MariaDB `SET SESSION TRANSACTION READ ONLY`, isolation `REPEATABLE READ`, then
  `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY`; PostgreSQL
  `BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY` with `statement_timeout`; SQLite
  `PRAGMA query_only = ON` and `BEGIN`.
- Streaming: MySQL unbuffered; PostgreSQL `DECLARE … NO SCROLL CURSOR` then
  `FETCH FORWARD 500`, falling back to a direct statement for `SHOW` and `EXPLAIN`, with
  `PdoPlaceholderEscaper` for a SQL source; SQLite steps. SQLite keeps `SqliteStatementGuard`.
- Keys: one column → `k IN (?, …)`; several → `(a, b) IN ((?, ?), …)`, or `IN (VALUES …)` on
  SQLite, because an `OR` chain passes its expression depth limit.
- `numeric` comes from the result's type; on SQLite from each value's own type.
- A statement with no columns throws `ExportFailedException('no_rows_returned', …)`.

- [ ] **Step 1: Write failing tests**
  - `test_export_streams_more_rows_than_any_cap`: 60,000 rows through `streamTable`; count and
    sum match; `memory_get_peak_usage` grows by less than 16 MB.
  - `test_export_applies_filter_sort_search_and_columns`.
  - `test_export_reads_rows_by_key`: single and composite keys, 1,500 keys.
  - `test_export_binary_is_whole`: a 100,000-byte value comes back equal.
  - `test_export_values_are_exact`: NULL, `''`, the largest unsigned 64-bit integer (MySQL),
    `12345678901234.56789` decimal, a double.
  - `test_export_sees_one_moment`: after `beginExport` and a first read, a row inserted on a
    second connection is not seen (PostgreSQL, SQLite in WAL mode, InnoDB).
  - `test_query_export_cannot_write`: `INSERT`, `DROP TABLE`, `SELECT 1; DROP TABLE x`, `COMMIT`,
    and on MySQL/MariaDB a procedure that inserts all throw; the table is unchanged; the next
    ordinary statement on the connection works and can write.
  - `test_query_export_rejects_statement_without_rows`.
- [ ] **Step 2:** `IT "test_export|test_query_export"` → FAIL, method missing.
- [ ] **Step 3: Implement.** **Step 4:** PASS on MariaDB, MySQL (10.1 port), PostgreSQL, SQLite.

### Task 5: SQL format with structure

**Files:**
- Modify: the three `*RowExport` traits
- Create: `app/Services/Export/Writers/SqlWriter.php`
- Test: `tests/Unit/Export/Writers/SqlWriterTest.php`,
  `tests/Integration/Drivers/SqlExportIntegration.php`

**Interfaces — Produces:**
- `SqlWriter(Closure $literal, Closure $quote, SqlExportOptions $options)`, with
  `SqlExportOptions(string $content, bool $dropTables, ?string $targetTable)` where `$content` is
  `structure_and_data|data|structure`. It implements `RowWriter` and adds
  `writeStatements(list<string>): void`, `writeComment(string): void` and
  `overrideIdentity(bool): void` (for the next table, from its `TableStructure`). The caller streams
  only `TableStructure::$insertColumns`, so generated columns never reach the writer.
- INSERTs hold 100 rows, and fewer when the statement passes 1 MB.

- [ ] **Step 1: Write failing tests**
  - Unit: 101 rows → two INSERTs; every statement ends in `;`; a comment holding a line break
    cannot leave its comment; a target table named `a"b` is quoted.
  - Integration `test_sql_export_restores_to_the_same_data`: export the fixture tables plus one
    with every common type, quotes, backslashes, line breaks, emoji, binary, NULL, a generated
    column, an identity or auto-increment column, a default, a check, a unique key, an index and a
    foreign key. Run the file in a second scratch database with the app's own `SqlSplitter` and
    driver. Compare columns, indexes, foreign keys, and every row. Insert one more row: its
    automatic id follows the highest.
  - `test_omitted_parts_are_reported`: a table with a trigger gives an `omitted` entry naming it;
    on PostgreSQL so does a column of an enum type.
  - `test_export_with_foreign_keys_restores_in_any_table_order`.
- [ ] **Step 2:** FAIL. **Step 3: Implement** per the spec's "SQL details". **Step 4:** PASS.

### Task 6: The worker side

**Files:**
- Create: `app/Jobs/RunExport.php`, and in `app/Services/Export/`: `ExportRunner.php`,
  `ExportStorage.php`, `ExportWorkerMonitor.php`, `ExportWriterFactory.php`, `ExportSource.php`
- Create: `app/Console/Commands/PruneExports.php` (`exports:prune`), `routes/console.php` entry
  (hourly)
- Modify: `app/Providers/DatabaseDriverServiceProvider.php` (listen to `JobPopping`)
- Test: `tests/Feature/Exports/ExportRunnerTest.php`, `ExportWorkerMonitorTest.php`,
  `ExportPruneTest.php`

**Interfaces — Produces:**
- `RunExport(string $exportId)`, `$tries = 1`, on connection `exports`.
- `ExportRunner::run(string $exportId): void`.
- `ExportWorkerMonitor::beat(): void`, `state(): array{status: 'online'|'busy'|'offline', extensions: list<string>}`.
  Online: a beat within 20 s. Busy: no such beat, but a running export with a fresh heartbeat.
- `ExportStorage::begin(DataExport): string` (the `.part` path), `commit(DataExport): void`,
  `discard(DataExport): void`, `prune(): int`, `failStalled(): int`, `assertRoom(int $bytes): void`.
- `ExportSource::fromArray(ExportSourceKind, array): self`, with `tables`, `request`, `keys`, `sql`.

**Decisions**
- Claim: `UPDATE … SET status='running' WHERE id=? AND status='queued'`; zero rows → return.
- Re-check after claiming: the user is active, owns the profile, has `data.export` (plus
  `sql.execute` for a query), and passes the profile policy; else `access_revoked`. The worker does
  not need the profile to be "connected" in the explorer, because it opens its own connection.
- Between rows, every 200 rows look at the clock; once a second save progress and heartbeat,
  read `cancel_requested`, and check time, size and free disk.
- Several tables: SQL → one file; XLSX → one file in the ZIP per table, like the others. ZIP
  entries come from finished temporary files, which are deleted afterwards.
- A lost connection, or any exception, ends in `failed` with the sanitized message and
  `discard()`. An unexpected exception is logged by class only and shown as "The export failed
  unexpectedly."
- Stalled = running with no heartbeat for `timeoutSeconds + 120`. A shorter limit would fail
  healthy exports: there is no heartbeat while the server searches for the next row.
- So that a dead worker does not hold a slot for an hour, the list reports `silentSeconds`, and
  cancelling an export that has been silent for 120 s ends it at once. A worker that is still
  alive sees on its next update that the row is no longer `running`, stops, and removes its file.

- [ ] **Step 1: Write failing tests** (with `FakeDriver`)
  - a completed export: status, counts, the file's content, no `.part`, source cleared,
    `expires_at` 24 h ahead;
  - running the job twice writes once;
  - for each of deactivated user, role without `data.export`, deleted profile, query without
    `sql.execute`: failed or cancelled, and `FakeDriver::$log` shows no connection;
  - the stream throws after 3 rows → failed, no files left;
  - cancel requested mid-stream → cancelled, no files left;
  - size limit, time limit and low disk each fail with their own code;
  - two tables named `a/b` and `a_b` → a ZIP with two distinct entries;
  - a password in a driver message never reaches `error_message`;
  - the monitor: offline, online after `JobPopping` on `exports` (not on `database`), busy;
  - prune removes expired files and orphans older than the retention, and nothing outside the
    disk; a stalled export is marked failed;
  - an export ended by someone else while its worker still runs leaves no file and keeps its status.
- [ ] **Step 2:** FAIL. **Step 3: Implement.** **Step 4:** PASS.

### Task 7: Service and API

**Files:**
- Create: `app/Services/Export/ExportService.php`, `app/Http/Controllers/Api/ExportController.php`,
  `app/Http/Requests/Exports/CreateExportRequest.php`, `app/Http/Presenters/ExportPresenter.php`,
  `app/Exceptions/Export/ExportRejectedException.php`
- Modify: `routes/api.php`, `bootstrap/app.php` (limiter `exports`, exception → 422),
  `app/Services/Database/TableDataService.php` (public
  `describe(User, ConnectionProfile, TableReference): TableShape`), `ConnectionProfileService`
  (deleting a profile cancels its pending exports)
- Test: `tests/Feature/Exports/ExportApiTest.php`,
  `tests/Integration/Exports/ExportApiIntegrationTest.php`

**Interfaces — Produces:** the five routes of the spec, named `api.exports.*`. Create body:
```
{ database, schema?, format,
  source: { kind: 'table'|'rows'|'tables'|'query', table?, tables?: [], sql?, name?,
            columns?: [], sort?, filter?, search?, keys?: [{col: value}] },
  options: { header?, delimiter?, nullText?, encoding?, protectFormulas?, layout?,
             content?, dropTables?, targetTable? } }
```
Response item: `id, name, fileName, connectionName, format, status, tablesTotal, tablesDone,
rowsWritten, rowsEstimate, bytesWritten, warnings, error: {code, message}|null, createdAt,
finishedAt, expiresAt, cancelRequested, silentSeconds`. The list adds `worker: {status, extensions}`.

- [ ] **Step 1: Write failing tests**
  - every route: guest 401; no `data.export` 403; another user's export 404;
  - a query export without `sql.execute` 403; two statements 422 `one_statement_only`;
  - unknown table or column 422; `rows` on a table without a key 422 `no_row_key`; 5,001 keys,
    201 tables, a fourth pending export each 422 with their own code;
  - `targetTable` is required for a SQL-format query export; options of another format are
    rejected;
  - create returns 201 and pushes `RunExport` on `exports` whose payload holds no SQL;
  - cancel of a queued export ends it at once; of a running one sets the flag and calls
    `cancelSession` with the stored session; of one silent for 120 s ends it; of a finished one 409;
  - download: 409 until completed, 410 after expiry, then 200 with `attachment`, `nosniff`,
    `no-store` and a correct non-ASCII file name; lowered permission → 403;
  - delete removes the file and refuses a running export;
  - audit entries hold the SHA-256 and not the SQL, filter values or keys;
  - integration (MariaDB, PostgreSQL, SQLite): connect → create → run the job → download, for
    one table, two tables and a query, checking the bytes.
- [ ] **Step 2:** FAIL. **Step 3: Implement.** **Step 4:** PASS, then `ALL` PHP checks.

### Task 8: Export store, dialog and tab

**Files:**
- Create: `resources/js/types/exports.ts`, `services/exports.ts`, `stores/exports.ts`,
  `components/export/ExportDialog.vue`, `components/export/TableChecklist.vue`,
  `components/workspace/tabs/ExportsTab.vue`
- Modify: `types/workspace.ts` (`'exports'`), `stores/workspace.ts` (title `Exports`),
  `components/workspace/tabRegistry.ts`, `utils/routes.ts`, `layouts/AppLayout.vue` (mount the
  dialog, start the store)
- Test: `stores/exports.spec.ts`, `components/export/ExportDialog.spec.ts`,
  `components/workspace/tabs/ExportsTab.spec.ts`

**Interfaces — Produces:**
```ts
type ExportTarget =
  | { kind: 'table'; connectionId: number; database: string; schema: string | null; table: string;
      columns?: string[]; view?: { sort; filter; search }; selectedKeys?: Record<string, unknown>[] | null }
  | { kind: 'tables'; connectionId: number; database: string; schema: string | null }
  | { kind: 'query'; connectionId: number; database: string | null; sql: string; name: string };
useExportsStore(): { items, worker, pending, dialog, openDialog(target), start(payload), cancel(id), remove(id), refresh() }
```
Polling: every 2 s while something is pending and the Exports tab is active, every 10 s while
pending otherwise, not while the page is hidden, and not at all when nothing is pending.

- [ ] **Step 1: Write failing tests**
  - store: both intervals, stop when idle, one output-panel message per export that ends, none
    for exports already finished when the page loaded;
  - dialog: options change with the format; "Current filter" shows only with a filter or search;
    selected rows disabled with the reason when there is no key; columns None → Start disabled;
    XLSX disabled with the reason when an online worker lacks `zip`, and enabled when offline;
    a query + SQL asks for a table name; API errors stay in the dialog; the last format is
    remembered; Start opens the Exports tab;
  - tab: progress "420,000 of ~1,250,000 rows"; offline shows "Waiting: no export worker is
    running" on queued rows only; a running export silent for 120 s shows "No progress for 2 min:
    the worker may have stopped. Cancel to end it."; warnings listed; each status offers the right buttons.
- [ ] **Step 2:** `npx vitest run` on the three files → FAIL. **Step 3: Implement**, following
  `MaintenanceDialog.vue` for the dialog frame. **Step 4:** PASS; `npx vue-tsc --noEmit` clean.

### Task 9: Where exports start

**Files:**
- Create: `resources/js/utils/exportMenus.ts`, `exportMenus.spec.ts`
- Modify: `components/explorer/ExplorerPanel.vue`, `components/workspace/tabs/TableDataTab.vue`,
  `components/editor/QueryResults.vue`, `components/workspace/tabs/QueryTab.vue`,
  `composables/useAppCommands.ts`, and their specs

**Interfaces — Consumes:** `useExportsStore().openDialog(target)`.

- [ ] **Step 1: Write failing tests**
  - explorer: "Export…" on tables, views and materialized views; "Export Tables…" on a database,
    schema and Tables group; disabled with the hint without `data.export`;
  - data tab: This Page and Selected Rows stay (CSV, JSON); "All Rows…" and "More Formats…" pass
    the sort, filter, search and selected keys; pending edits are never passed;
  - query result: "Full Result…" passes the statement's **whole** text, cut from the script that
    was run by the statement's `range` (the API returns only its first 2,000 characters), also
    after the editor text has changed; a statement over 2,000 characters arrives whole;
  - Export Wizard opens the dialog for the explorer's selection, and is disabled with a reason
    when nothing that can be exported is selected; "Exports" in the Tools menu opens the tab.
- [ ] **Step 2:** FAIL. **Step 3: Implement.** **Step 4:** PASS; `npx vue-tsc --noEmit` clean.

### Task 10: Docs, worker set-up and end-to-end checks

**Files:**
- Create: `docs/phase-7a-export.md`
- Modify: `README.md`, `docs/phase-4-sql-workspace.md`, `docs/phase-5-data-management.md` (their
  export limits), `composer.json` (`dev` also listens to `exports`)

- [ ] **Step 1: Docs:** the worker command for Windows, a Supervisor example, the scheduler line,
  `composer install` with `zip`, formats and options, limits and their variables, files not
  encrypted at rest, known limits, MySQL 8 unverified.
- [ ] **Step 2:** `npm run build`, then `ALL`. Expected: no failures; skips only for non-transactional
  DDL.
- [ ] **Step 3: Browser**, on port 8001 with a real worker process and a scratch database:
  one table, filtered, selected rows, several tables, full query result; each format downloaded and
  read; cancel during a slow query; stop the worker and see "Waiting", start it and see the export
  finish; kill the worker mid-export, see the "No progress" hint and end it with Cancel. The worker
  runs as a background command, not from `launch.json` (it has no port). Then drop the scratch database, delete the
  export files and stop the worker started here.
- [ ] **Step 4: Final review** with the executing skill's procedure, then one fix pass.
