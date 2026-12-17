# Phase 7B Import Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Users with `data.import` can upload a CSV, TXT, JSON, XML or XLSX file, map it to
an existing or new table and import it in the background, or run an SQL file, with a report
of every bad row.

**Architecture:**
- The browser uploads pieces to a private disk; a `data_imports` row tracks one import from
  upload to report. Jobs carry only its id and run on the existing `exports` queue.
- `ImportInspector` reads the file for fields, types and a preview. `ImportRunner` pumps
  records through a `CellConverter` into the driver. `SqlFileRunner` runs scripts.
- Readers know nothing about databases. Drivers implement `RowImportInterface` and own all
  SQL, types and error classes.
- The frontend has one store, one wizard dialog and one Imports tab.

**Tech Stack:** Laravel 12 / PHP 8.2, PDO, database queue, openspout 4.28, XMLReader,
PHPUnit 11, Larastan level 8, Vue 3 + TS, Pinia, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-13-phase-7b-import-design.md`. Read it first.

## Global Constraints

- **Never commit unless the user asks.** Each task ends uncommitted. Never `git stash`.
- **Branch:** `phase7b-import`.
- Never print, log or commit credentials, or values from `.env` and `.env.testing`.
- Do not modify `php.ini`. Use `php -d extension=pdo_pgsql -d extension=zip …`.
- Tests and scratch work create and drop only `dbstudio_it_*` databases and files, and never
  database accounts.
- `declare(strict_types=1)`, PSR-12, constructor DI. Controllers hold no engine logic;
  drivers own all SQL; identifiers go through `quoteIdentifier()`, values are bound.
- A value is stored as it was in the file, or its row is bad. Never cut, rounded or replaced.
- File content, values and SQL never reach the jobs table, audit log or log files. Only the
  owner sees them in API responses.
- Limits, exactly: 4 MB pieces, 1 GB per file, 16 MB per row or SQL statement, 1,000
  columns, 3 unfinished imports per user, 500 MB free disk, 3,600 s, 24 h retention,
  1,000 rows inspected, 50 rows previewed, batches of 500 rows and 512 KB, 100 bad rows
  listed in "all or nothing", 1,000 allowed by default in "skip", 1,000 reported.
- No new dependency.
- Pint runs only on `app routes bootstrap/app.php config/database-connections.php tests database`.
- MySQL 8 is unavailable and stays documented as unverified.

**Checks used below**
- `UNIT <path>` = `php -d extension=zip vendor/bin/phpunit <path>`
- `IT <filter>` = `php -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit --testsuite Integration --filter "<filter>"`
- `ALL` = full PHPUnit with both extensions, Larastan, Pint, `npx vitest run`, `npx vue-tsc --noEmit`.

## Review Focus

1. **A server problem taken for a bad row:** deadlock, lock timeout, lost connection, full
   disk, missing privilege. Expected: the import fails; "skip" must not commit the rest.
   (Tasks 4, 6)
2. **The commit itself fails:** deferred foreign keys on PostgreSQL and SQLite. Expected:
   status failed, 0 rows reported as imported. (Tasks 4, 6)
3. **Values a server changes without an error:** decimals rounded to the column's scale,
   `1.5` into an integer, fractions of a second. Expected: a bad row. (Task 5)
4. **A value larger than `max_allowed_packet`** (1 MB on XAMPP), which drops the
   connection. Expected: one bad row, not a failed import. (Task 4)
5. **Two requests at once:** the same piece sent twice, Start clicked twice, Cancel during
   Start. Expected: one import, an undamaged file. (Task 7)

---

### Task 1: Import record, storage and limits

**Files:**
- Create: `database/migrations/2026_12_13_000100_create_data_imports_table.php`,
  `app/Models/DataImport.php`, `database/factories/DataImportFactory.php`,
  `app/Enums/{ImportFormat,ImportStatus}.php`, `app/Data/Import/ImportLimits.php`,
  `app/Services/Import/ImportStorage.php`,
  `app/Exceptions/Import/{ImportFailedException,ImportRejectedException}.php`
- Modify: `config/database-connections.php` (key `imports`), `config/filesystems.php` (disk
  `imports`), `config/queue.php`, `.env.example`, `.gitignore` rule as for exports,
  `app/Providers/DatabaseDriverServiceProvider.php`, `app/Services/Export/ExportWorkerMonitor.php`
- Test: `tests/Feature/Imports/{DataImportModelTest,ImportStorageTest}.php`, extend
  `tests/Feature/Exports/ExportWorkerMonitorTest.php`

**Interfaces — Produces:**
- `ImportFormat`: `csv|txt|json|xml|xlsx|sql`; `needsZip(): bool`, `positionName(): string`
  (`line` for csv, txt, json, sql; `row` for xlsx; `record` for xml).
- `ImportStatus`: `uploading|inspecting|ready|queued|running|completed|failed|cancelled`;
  `isFinished(): bool`, `isWorking(): bool` (inspecting, queued, running).
- `DataImport` (UUID): `user_id`, `connection_profile_id` (nullable, null on delete),
  `connection_name`, `name`, `format`, `status`, `file_path`, `file_bytes`, `received_bytes`,
  `target` (encrypted: `database`, `schema`, `table`|null), `options` (encrypted),
  `inspection` (encrypted), `bad_rows` (encrypted list, at most 1,000), `cancel_requested`,
  `session_id`, `bytes_read`, `rows_read`, `rows_inserted`, `rows_updated`, `rows_kept`,
  `rows_bad`, `statements_run`, `warnings`, `error_code`, `error_message` (encrypted, server
  messages quote values), `rejected_path`, `heartbeat_at`, `started_at`, `finished_at`,
  `expires_at`, timestamps. `$hidden`: `options`, `inspection`, `session_id`, `file_path`,
  `rejected_path`. Scope `unfinished()`.
- `DataImport::finish(ImportStatus $status, ?string $errorCode = null, ?string $message = null, ?ImportStatus $from = null): bool`,
  guarded like `DataExport::finish()`; nulls `options`, `inspection`, `session_id`. It is a
  query update, which skips casts: it encrypts the message itself.
- `ImportLimits::fromConfig(array): self` with the values in Global Constraints.
- `ImportStorage`: `begin(DataImport)`, `append(DataImport, int $offset, string $bytes): int`
  (returns the bytes received; under `flock`), `path()`, `tempDirectory()`,
  `rejectedPath()`, `discard()` (keeps the rejected rows), `discardAll()`, `assertRoom()`,
  `failStalled(): int`, `abandon(): bool`, `prune(): int`.
- `ImportFailedException(string $errorCode, string $message)`;
  `ImportRejectedException(string $errorCode, string $message, int $status = 422)`.

- [ ] **Step 1: Write failing tests**
  - `test_content_is_encrypted_at_rest`: `options`, `inspection`, `bad_rows` and
    `error_message` with `secret_marker` do not contain it in the raw row.
  - `test_finishing_clears_options_inspection_and_session`; `test_it_ends_only_once`.
  - `test_pieces_are_appended_in_order`: `append(0,'abc')` → 3, `append(3,'de')` → 5, file `abcde`.
  - `test_a_repeated_piece_is_ignored`: `append(0,'abc')` again → 5, file unchanged.
  - `test_a_gap_is_refused`: `append(9,'x')` → `upload_offset`.
  - `test_more_bytes_than_announced_are_refused` → `upload_too_long`.
  - `test_prune_removes_never_started_imports_after_24_hours`, rejected rows after their
    24 hours, and orphan files; `test_prune_keeps_a_running_import`.
  - `test_the_disk_is_private`; `test_a_running_or_inspecting_import_makes_the_worker_busy`.
  - `test_queue_retry_outlasts_both_time_limits`.
- [ ] **Step 2:** `UNIT tests/Feature/Imports` → FAIL, class `DataImport` not found.
- [ ] **Step 3: Implement.** `retry_after` = the larger of both timeouts + 600. Root
  `storage_path('app/imports')`. `ExportWorkerMonitor::state()` also counts working imports.
- [ ] **Step 4:** PASS.

### Task 2: Reading text formats

**Files:**
- Create in `app/Services/Import/Readers/`: `RecordReader.php` (interface), `TextInput.php`,
  `CsvReader.php`, `TxtReader.php`, `JsonReader.php`, `JsonObjectScanner.php`, `XmlReader.php`
- Create: `app/Data/Import/{ImportRecord,MissingValue}.php`
- Test: `tests/Unit/Import/Readers/{TextInput,Csv,Txt,Json,Xml}ReaderTest.php`

**Interfaces — Produces:**
- `RecordReader`: `open(string $path): void`, `fields(): list<string>` (known after `open()`
  for CSV, TXT and XLSX; empty for JSON and XML, whose fields come with each record),
  `records(): iterable<ImportRecord>`, `bytesRead(): int`, `close(): void`.
- `ImportRecord(int $position, array<string, string|bool|RawBytes|null> $values, ?string $error = null)`.
  Numbers are strings as written. A field not in `$values` is missing.
- `MissingValue`: enum with one case, `Value`; a column that gets its default.
- `TextInput(string $path, ExportEncoding $encoding)`: `read(): ?string` gives UTF-8 blocks
  that never split a character; undecodable bytes become the byte `FF`; `bytesRead()`.
- `CsvReader(string $delimiter, bool $header, ExportEncoding, string $nullText, bool $undoFormulaProtection)`,
  `TxtReader(bool $header, ExportEncoding)`, `JsonReader()`, `XmlReader()`.
- Without a header, fields are `column1`, `column2`, … Repeated names go through
  `ValueText::uniqueNames()`.
- File-level errors are `ImportFailedException`: `invalid_file`, `row_too_large`,
  `too_many_columns`, `empty_file`.

- [ ] **Step 1: Write failing tests** (values exact)
  - TextInput: UTF-8 BOM dropped; UTF-16LE surrogate pair split over two blocks; `E9` in
    Windows-1252 → `é`; lone surrogate and Windows-1252 `81` → `FF`.
  - CSV: `1,"A ""B"", c"` → `['1','A "B", c']`; line break in quotes, and the next record's
    position counts both lines; LF, CRLF and no final line end; `,,` → NULLs and `""` → `''`;
    NULL text `\N` quoted stays text; delimiter `;` and tab; `"'=1+1"` → `=1+1` only with undo
    on, and `'abc` stays; `FF` in a row → record error "not valid UTF-8"; 3 fields under a
    2-field header → record error; an unclosed quote at the end → `invalid_file` with the line
    it opened; a row over the limit → `row_too_large`; a blank line is skipped.
  - TXT: `\t \n \r \\` decoded, `\N` NULL, unknown `\x` → record error.
  - JSON: array and one object per line; `12345678901234567890` and `1.10` kept as written;
    `null`, `true`; nested value → its JSON text; escapes and surrogates; broken object per
    line → record error; broken array → `invalid_file`; a top-level object → `invalid_file`;
    a key twice in one object → record error.
  - XML: 7A's form with `xsi:nil`, `encoding="base64"` → `RawBytes`; the free form with child
    elements and with attributes; nested element → record error; any `<!DOCTYPE` →
    `invalid_file`, with a test whose entity points at a local file.
  - Each reader on 200,000 records keeps peak memory growth under 16 MB.
- [ ] **Step 2:** `UNIT tests/Unit/Import/Readers` → FAIL, classes missing.
- [ ] **Step 3: Implement.** Own CSV parser: `fgetcsv` cannot tell `""` from nothing.
  `JsonObjectScanner` finds one object's members and keeps number text; strings go through
  `json_decode`. XMLReader with `LIBXML_NONET` and without `LIBXML_PARSEHUGE`, so one XML value
  is at most 10 MB.
- [ ] **Step 4:** PASS.

### Task 3: XLSX, and detecting types

**Files:**
- Create: `app/Services/Import/Readers/XlsxReader.php`, `app/Services/Import/ReaderFactory.php`,
  `app/Services/Import/TypeDetector.php`, `app/Data/Import/DetectedField.php`,
  `app/Enums/DetectedType.php`
- Test: `tests/Unit/Import/Readers/XlsxReaderTest.php`, `tests/Unit/Import/TypeDetectorTest.php`,
  `tests/Unit/Import/RoundTripTest.php`

**Interfaces — Produces:**
- `XlsxReader(string $tempDirectory, ?string $sheet, bool $header)`; `sheets(): list<string>`.
- `ReaderFactory::make(ImportFormat, array $options, string $tempDirectory): RecordReader`.
  Option keys: `delimiter`, `header`, `encoding`, `nullText`, `undoFormulaProtection`, `sheet`.
- `DetectedType`: `integer|decimal|boolean|date|datetime|text`.
- `DetectedField(string $name, DetectedType $type, int $maxLength, int $digits, int $scale, bool $nullable)`.
- `TypeDetector::add(ImportRecord): void`, `fields(): list<DetectedField>` in order of first
  appearance.

- [ ] **Step 1: Write failing tests**
  - XLSX: text, integer, `1.5`, boolean, date `2024-02-29` and date-time `2024-02-29 13:05:00`,
    formula → its stored value, error cell → record error, empty cell → NULL, empty row
    skipped with later positions right, second sheet by name, unknown sheet → `invalid_file`.
  - A file that is not a ZIP → `invalid_file`; one whose entries announce more than 2 GB
    unpacked → `file_too_large`, before any entry is read.
  - Types: `['1','-20']` integer; `['1','2.50']` decimal, digits 3, scale 2; `['00123']` text;
    20 digits integer with digits 20; `true/false` boolean, `0/1` integer; dates; mixed → text;
    all NULL → text, nullable.
  - `RoundTripTest`: 7A's writers and these readers give back the same values for CSV, TXT,
    JSON, XML, XLSX: NULL, `''`, quotes, line breaks, emoji, `=1+1` (CSV with both protection
    options on), binary (`0x…` text, `RawBytes` from XML), 20-digit integer. XLSX is the
    exception for `''`, which comes back as NULL.
- [ ] **Step 2:** FAIL. **Step 3: Implement** with openspout's reader, `SHOULD_PRESERVE_EMPTY_ROWS`
  on (for positions), and its temp folder set to the import's. **Step 4:** PASS.

### Task 4: Writing rows in the engines

**Files:**
- Create: `app/Contracts/Database/RowImportInterface.php`,
  `app/Data/Database/Import/{ImportTable,ImportColumn,ImportWrite,ImportBatchResult}.php`,
  `app/Enums/{ImportValueKind,DuplicateAction}.php`,
  `app/Exceptions/Database/RowRejectedException.php`,
  `app/Drivers/Pdo/PdoRowImport.php`, `app/Drivers/MySQL/MySqlRowImport.php`,
  `app/Drivers/PostgreSQL/PostgreSqlRowImport.php`, `app/Drivers/SQLite/SqliteRowImport.php`
- Modify: the three drivers, `app/Enums/DriverFeature.php` (`DataImport = 'data_import'`),
  `tests/Fixtures/Drivers/FakeDriver.php`
- Test: `tests/Integration/Drivers/RowImportIntegration.php` (trait used by all four driver
  tests), `tests/Unit/Drivers/` additions for error classes

**Interfaces — Produces:**
- `ImportValueKind`: `integer|decimal|float|boolean|date|datetime|time|binary|text|other`.
- `ImportColumn(string $name, string $dataType, ImportValueKind $kind, ?int $scale, bool $nullable, bool $hasDefault, bool $generated)`.
  `scale` is decimals, or digits of a second. Auto-increment counts as a default.
- `ImportTable(TableReference $table, list<ImportColumn> $columns, list<list<string>> $keys, bool $transactional)`;
  `version(): string` (sha256). `keys` has the primary key first, then plain unique keys.
- `DuplicateAction`: `report|keep|update`.
- `ImportWrite(ImportTable $table, list<string> $columns, DuplicateAction $duplicates, ?list<string> $key, int $timeoutSeconds)`.
- `ImportBatchResult(int $inserted, int $updated, int $kept)`.
- `RowImportInterface`:
  - `importTable(TableReference): ?ImportTable`
  - `importColumnType(DetectedField): string`, a type the designer accepts; needs no connection
  - `beginImport(ImportWrite): void`
  - `insertRows(list<list<string|int|bool|RawBytes|MissingValue|null>> $rows): ImportBatchResult`,
    all of the batch or none (a batch has at most 512 KB); `@throws RowRejectedException|DatabaseDriverException`
  - `maxBatchRows(): int`
  - `commitImport(): void`, `rollBackImport(): void`, `endImport(): void` (restores the session)
- `RowRejectedException extends QueryExecutionException`: only for errors the data caused.

**Engine rules**
- **MySQL, MariaDB:** `sql_mode` `STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO` (zero dates from 7A
  must come back), restored at the end. Keep: `ON DUPLICATE KEY UPDATE k = k`, inserted =
  affected rows. Update: the same with the mapped columns, and updates counted in a session
  variable, because affected rows cannot tell inserted from unchanged. Rejected: SQLSTATE
  classes 22 and 23, 45000, and codes 1048, 1264, 1265, 1292, 1364, 1366, 1406, 1452. Never 1205,
  1213. A row larger than `max_allowed_packet` minus 64 KB is rejected before it is sent.
  Tables without transactions use batches of 1.
- **PostgreSQL:** `ON CONFLICT (key) DO NOTHING`, or `DO UPDATE … RETURNING (xmax = 0)`.
  `OVERRIDING SYSTEM VALUE` when an identity column is mapped. A savepoint for each batch.
  Rejected: classes 22, 23 and codes 21000, P0001. Before commit, each mapped column's owned
  sequence moves to the table's maximum if that is past the sequence's value.
- **SQLite:** one prepared row at a time inside the batch's savepoint; missing values are left
  out of the statement. Update: `DO NOTHING`, then `UPDATE` when nothing was inserted.
  Rejected: `SQLITE_CONSTRAINT` (19), `SQLITE_MISMATCH` (20), `SQLITE_TOOBIG` (18).
- Batch rows also stay under the engine's parameter limit (65,535; SQLite needs none).
- Types: integer → `bigint` (over 18 digits `decimal(n,0)`); decimal → `decimal(n+4,s)` /
  `numeric`; boolean → `tinyint(1)` / `boolean`; text → `varchar(255)` up to 100 characters
  seen, else `longtext` / `text`. SQLite: `INTEGER`, `NUMERIC` (over 15 digits `TEXT`), `TEXT`.

- [ ] **Step 1: Write failing tests** in the trait, on every engine
  - `test_import_rows_of_every_type`: values read back equal, with 64-bit limits, emoji,
    bytes 0 to 255, NULL, `''`, id 0 and a default for `MissingValue`.
  - `test_a_bad_batch_changes_nothing_and_the_rest_can_go_on`: 3 rows, the second a duplicate →
    `RowRejectedException`; then row 1 alone succeeds; commit; 1 row.
  - `test_keep_and_update_count_rows`: 2 existing (one identical, one different) and 1 new →
    keep (1, 0, 2); update (1, 2, 0).
  - `test_rolling_back_leaves_nothing`; `test_ending_restores_the_session`.
  - `test_too_long_and_out_of_range_values_are_rejected` (MySQL, PostgreSQL).
  - `test_a_lock_timeout_is_not_a_bad_row`: a second connection holds the row → not
    `RowRejectedException`.
  - `test_a_row_over_the_packet_limit_is_rejected` (MySQL, MariaDB); the connection still works.
  - `test_a_failed_commit_leaves_nothing` (PostgreSQL, SQLite: `DEFERRABLE INITIALLY DEFERRED`).
  - `test_sequences_move_forward_only` (PostgreSQL).
  - `test_a_table_without_transactions_is_reported` (MySQL: MyISAM → `transactional` false).
  - `test_generated_columns_and_keys_are_described`, partial and expression indexes left out.
- [ ] **Step 2:** `IT "RowImport|test_import|test_keep|test_a_"` → FAIL, method missing.
- [ ] **Step 3: Implement.** **Step 4:** PASS on MariaDB, MySQL (10.1 port), PostgreSQL, SQLite.

### Task 5: Converting values

**Files:** Create `app/Services/Import/CellConverter.php`, `app/Enums/ImportDateOrder.php`.
Test: `tests/Unit/Import/CellConverterTest.php`

**Interfaces — Produces:**
- `ImportDateOrder`: `iso|dmy|mdy`.
- `CellConverter(DatabaseType, ImportDateOrder)`;
  `convert(string|bool|RawBytes|null $value, ImportColumn $column): string|int|bool|RawBytes|null`,
  `@throws ValueRejected` (message only, for example "“abc” is not a whole number.").

- [ ] **Step 1: Write failing tests**
  - integer: `-20`, `+5`, `3.0` → `3`; `1.5`, `abc`, `''`, `0x1` rejected; 20 digits kept;
    `true` → 1.
  - decimal scale 2: `1.50`, `1.500` accepted, `1.505` rejected; `1e3` accepted as `1000`;
    float: any number; `NaN` and `Infinity` only on PostgreSQL.
  - boolean: `true false t f yes no 1 0`, any case; `2` rejected.
  - date `dmy`: `29/02/2024`, `29.02.2024`, `29-2-2024` → `2024-02-29`; `30/02/2024` and
    `2024-02-29` rejected; `mdy` `02/29/2024 13:05` in a datetime → `2024-02-29 13:05:00`.
  - ISO is passed on unchanged on MySQL and PostgreSQL (the server judges it, `infinity`
    included); SQLite requires an ISO form or a number.
  - datetime with scale 0 and `.500` rejected, `.000` accepted.
  - binary: `0xFF00`, `RawBytes`; `0xF` and `abc` rejected; NULL stays NULL for every kind.
  - text longer than 60 characters is shortened in the message, not in the value.
- [ ] **Step 2:** FAIL. **Step 3: Implement.** **Step 4:** PASS.

### Task 6: The worker side

**Files:**
- Create: `app/Jobs/{InspectImport,RunImport}.php`, `app/Services/Import/{ImportInspector,ImportRunner,ImportProgress,RowImporter,SqlFileRunner,RejectedRows}.php`,
  `app/Support/Sql/SqlFileReader.php`, `app/Data/Import/{ImportPlan,ColumnMapping}.php`
- Modify: `app/Support/Sql/SqlSplitter.php`, `app/Console/Commands/PruneExports.php`
- Test: `tests/Unit/Sql/SqlFileReaderTest.php`,
  `tests/Feature/Imports/{ImportInspectorTest,ImportRunnerTest,SqlImportRunnerTest}.php`

**Interfaces:**
- Consumes: Tasks 1 to 5; `ExportWorkerMonitor::beat()`; `SchemaEditorInterface`.
- Produces:
  - `InspectImport(string $importId)`, `RunImport(string $importId)`; both call
    `ImportStorage::failStalled()` and `prune()` first.
  - `inspection` array: `fields` (name, type, maxLength, nullable, `suggestedType`), `rows`
    (50 lists of cells as text, NULL as null, bytes as `0x…`), `sheets`, `table` (the target's
    columns, keys, `transactional`, `version`) or null, `badRows` (those among the 1,000), `error`.
  - `ColumnMapping(string $field, string $column)`.
  - `ImportPlan::fromArray/toArray`: `mappings`, `tableVersion`, `newTable` (definition and plan
    hash) or null, `duplicates`, `key`, `skipBadRows`, `maxBadRows`, `dateOrder`, `reader`.
  - `SqlSplitter::splitPart(string $buffer, string $delimiter): array{statements: list<SqlStatement>, consumed: int, delimiter: string}`:
    only statements whose delimiter is in the buffer; a `DELIMITER` line only when its line end
    is there.
  - `SqlFileReader(string $path, SqlDialect)`: `statements(): iterable<SqlStatement>` with lines
    of the whole file, `bytesRead()`. It doubles its buffer when no statement ends in it.

**Behaviour**
- Claiming, re-authorizing, stalled jobs, cancel, sanitizing and the audit entry follow
  `ExportRunner` and `ExportProgress`.
- An inspection that fails leaves the import `ready` with `inspection.error`, so that other
  options can be tried. It never ends the import.
- Run: re-read the target; `tableVersion` differs → `table_changed`. A new table is planned
  again, its hash compared, then created and audited as `schema.change`. When no row is kept
  it is dropped, but only if it is empty.
- Batch fails with `RowRejectedException` → its rows one by one. Records with an `error` and
  values the converter rejects are bad rows too. Any other exception fails the import.
- All or nothing: at the first bad row the outcome is settled; go on to the end or to 100 bad
  rows, roll back, status `failed`, code `bad_rows`, counts of imported rows 0.
- Skip: over `maxBadRows` → roll back, `too_many_bad_rows`. Otherwise commit, `completed`.
- A field that first appears after the inspected rows is counted in a warning that names it.
- `RejectedRows` writes the CSV with `CsvWriter`, formula protection off, columns = fields plus
  `import_error`.
- SQL: `executeQuery()` per statement with the remaining time as its limit and one result row
  at most; roll back an open transaction at the end, with a warning when the file ended
  normally; then disconnect, because the script may have changed the session. Server text goes
  through `SqlSecretRedactor` and the sanitizer. A line starting with `\` and `COPY … FROM stdin`
  give `unsupported_statement`.

- [ ] **Step 1: Write failing tests** (`FakeDriver` for the runner)
  - Splitter: for each dialect's existing sample scripts, a reader with every buffer size from
    1 to the script's length gives the same statements and lines as `split()`.
  - `test_a_16_mb_statement_is_refused`; `test_memory_stays_flat_on_a_large_file`.
  - Inspector: fields, types, 50 rows, the target's columns; suggested types for a new table;
    bad options → `ready` with the error; cancelled while inspecting.
  - Runner: all rows in batches of 500; bad row in the middle, both modes; 101 bad rows stop
    the first mode; `maxBadRows` + 1; converter and server reasons carry position and column;
    rejected CSV bytes exact; `test_a_lost_connection_fails_the_import_in_skip_mode`;
    `test_a_failed_commit_reports_no_rows`; table changed; access revoked; user deactivated;
    connection deleted; double delivery; cancel between batches; time limit; new table created,
    kept, dropped when nothing was imported, and left alone when someone else filled it.
  - SQL: order; stop at the first error with number and line; open transaction rolled back;
    password redacted; `ATTACH` refused; `COPY` message; connection closed afterwards.
  - The file is gone after every ending; rejected rows stay.
- [ ] **Step 2:** `UNIT tests/Feature/Imports tests/Unit/Sql` → FAIL. **Step 3: Implement.**
  **Step 4:** PASS, and `UNIT tests/Unit` still green (the splitter is shared).

### Task 7: Service and API

**Files:**
- Create: `app/Services/Import/ImportService.php`, `app/Http/Controllers/Api/ImportController.php`,
  `app/Http/Requests/Imports/{CreateImportRequest,InspectImportRequest,StartImportRequest}.php`,
  `app/Http/Presenters/ImportPresenter.php`
- Modify: `routes/api.php`, `bootstrap/app.php` (rate limiter, untrimmed input, exception
  rendering), `app/Services/Database/ConnectionProfileService.php`,
  `app/Services/Database/EngineCatalog.php` if features are listed there
- Test: `tests/Feature/Imports/ImportApiTest.php`,
  `tests/Integration/Imports/ImportApiIntegrationTest.php`

**Interfaces — Produces:**
- Routes as in the spec, names `imports.*`. `{import}` resolves only the user's own.
- `ImportService`: `create`, `append(User, DataImport, int $offset, string $bytes): DataImport`,
  `inspect(User, DataImport, array $options)`, `start(User, DataImport, ImportPlan)`, `recent`,
  `cancel`, `delete`, `rejected(): string` (path), `cancelForConnection(User, ConnectionProfile)`.
- JSON of an import: `id, name, connectionId, connectionName, format, positionName, status,
  target, fileBytes, receivedBytes, bytesRead, rows {read, inserted, updated, kept, bad},
  statementsRun, warnings, error, hasRejectedRows, cancelRequested, silentSeconds, createdAt,
  finishedAt, expiresAt`; `GET /imports/{id}` adds `inspection` and `badRows`.
- Start body: `mappings[]`, `newTable` (`definition`, `planHash`) or null, `duplicates`, `key`,
  `badRows` (`stop|skip`), `maxBadRows` (1 to 100,000), `dateOrder`,
  `acceptNoRollback`. For SQL: `{}`.
- The wizard previews a new table with the existing `schema/preview` endpoint.

- [ ] **Step 1: Write failing tests**
  - Permissions for each endpoint: without `data.import` 403; without `records.modify` 403; new
    table without `schema.modify` 403; SQL without `sql.execute` or `schema.modify` 403; a
    connection the user cannot use 403; another user's import 404.
  - Create: over 1 GB → 422; fourth unfinished → `too_many_imports`; a read-only or unsupported
    engine's message.
  - Upload: in order; repeated; gap 422; a 5 MB piece 413; after the end; another user 404.
  - Inspect before the upload is complete → 409; while working → 409.
  - Start refuses: unknown field or column, a column twice, a generated column, a required
    column left out (named), duplicates without a fully mapped key, no mapping at all, an
    inspection with an error, a table without rollback when not accepted.
  - `test_starting_twice_queues_one_job` (guarded update from `ready`);
    `test_cancel_wins_over_a_start_in_progress`.
  - Changing or deleting a connection cancels its imports before the old settings are gone.
  - Audit: `import.create`, `import.finish`, `import.cancel`, `import.delete` with the spec's
    fields; an SQL file's SHA-256, computed by the worker, is in `import.finish`.
  - No value or SQL in `jobs`, `audit_logs` or the list response;
    the rejected CSV is an attachment with `nosniff` and `no-store`.
  - Integration, each engine: upload → inspect → start → rows in the table, with the sync queue.
- [ ] **Step 2:** FAIL. **Step 3: Implement.** Pieces are read with `getContent()`. Rate limits:
  create and inspect 20 per minute, pieces 600 per minute. **Step 4:** PASS, then the PHP part
  of `ALL`.

### Task 8: Import store and wizard

**Files:**
- Create: `resources/js/types/imports.ts`, `services/imports.ts`, `stores/imports.ts`,
  `components/import/{ImportWizard,ImportFileStep,ImportPreviewStep,ImportColumnsStep,ImportOptionsStep}.vue`,
  `utils/importMapping.ts`
- Modify: where `ExportDialog` is mounted, `utils/routes.ts`
- Test: `stores/imports.spec.ts`, `components/import/ImportWizard.spec.ts`, `utils/importMapping.spec.ts`

**Interfaces — Produces:**
- `ImportTarget = { kind: 'table' | 'new-table' | 'sql'; connectionId; database; schema; table? }`.
- `useImportsStore()`: `items, worker, loaded, error, pending, wizard, refresh, startWatching,
  stopWatching, openWizard(target), closeWizard, upload(target, file, format, onProgress, signal),
  inspect, start, cancel, remove`. Polling as in `stores/exports.ts`; one shared helper rather
  than a copy (`composables/usePolledList.ts`), used by both stores.
- `matchColumns(fields, columns): Record<string, string | null>`: by name, ignoring case,
  spaces, `_` and `-`; exact matches first; no column twice; generated columns never.
- `missingColumns(columns, mapping): string[]`.

- [ ] **Step 1: Write failing tests**
  - Upload sends 4 MB pieces in order, resumes from the server's offset after a network error
    (3 tries), and stops when aborted, cancelling the import.
  - Format suggested from `.csv .tsv .txt .json .jsonl .ndjson .xml .xlsx .sql`; unknown → CSV.
  - Matching: `Full Name` ↔ `full_name`; skip; missing required columns block Start with names.
  - Changing a preview option reads the file again; an inspection error is shown and can be
    corrected; a late answer does not replace a newer one.
  - New table: editing a type or name asks for the DDL again; Start stays disabled until the
    shown SQL is current.
  - Duplicates are offered only for keys that are fully mapped; the MySQL note; the tick for
    tables without rollback; "Skip" shows its limit field.
  - SQL: file, then one page with the warnings, then Start.
  - No worker → the message, at the preview already.
- [ ] **Step 2:** `npx vitest run` on these files → FAIL. **Step 3: Implement**, following
  `ExportDialog.vue` for look, focus and keys. **Step 4:** PASS; the exports specs stay green.

### Task 9: Imports tab and entry points

**Files:**
- Create: `resources/js/components/workspace/tabs/ImportsTab.vue`, `utils/importMenus.ts`
- Modify: `types/workspace.ts`, `components/workspace/tabRegistry.ts`,
  `composables/useAppCommands.ts`, the explorer's node menu, `TableDataTab` or its toolbar,
  `WelcomeTab.vue` (Phase 7 `done: true`)
- Test: `ImportsTab.spec.ts`, `importMenus.spec.ts`, `useAppCommands.spec.ts`

**Interfaces — Produces:** `importTargets(node, supportsSchemas): ImportTarget[]` and
`importMenuEntries(node, { supportsSchemas, permissions, open })`.

- [ ] **Step 1: Write failing tests**
  - Menus: table → "Import…"; database (or schema) and Tables group → "Import into New Table…"
    and "Run SQL File…"; view → none. Each disabled with its missing permission named.
  - Import Wizard command opens for the selected node; unavailable without a usable one.
  - Tab: progress in percent, rows for XLSX; counts of a finished import; bad rows with
    position, column and reason; "Download rejected rows"; "Nothing was imported" on a failed
    one; cancel; delete; the waiting text without a worker.
  - When an import completes: one message; open data tabs of that table show "Refresh"; a new
    table or an SQL file reloads that database in the explorer, as `TableDesigner.vue` does
    after Apply.
- [ ] **Step 2:** FAIL. **Step 3: Implement.** **Step 4:** PASS; `npx vue-tsc --noEmit` clean.

### Task 10: Round trips, docs and end-to-end checks

**Files:** Modify `README.md`, `docs/` pages that describe exports and the worker,
`app/Drivers/README.md`, `.env.example`. Test: `tests/Integration/Imports/RoundTripIntegrationTest.php`

- [ ] **Step 1: Write the round-trip tests**, each engine: a table with every supported type is
  exported in each format, imported into an empty copy and compared; 7A's SQL file restored
  into a second scratch database through `SqlFileRunner`; a 300,000-row CSV with memory growth
  under 32 MB and its time recorded; on MariaDB a file from the installed `mysqldump` with a
  trigger and a routine. A difference is a bug in Tasks 2 to 6 unless the spec lists it.
- [ ] **Step 2: Docs:** formats, what each option does, the two failure modes, limits, two
  workers, known limits from the spec, plus: one XML value is at most 10 MB, an empty XLSX cell
  is NULL, `BEFORE`/`AFTER UPDATE` triggers run for kept rows on MySQL, a crash can leave a new
  empty table.
- [ ] **Step 3:** `npm run build`, then `ALL`. Expected: no failures; skips only those known.
- [ ] **Step 4: Browser**, port 8001 with a real worker and scratch databases on MariaDB and
  PostgreSQL: each format once; a new table; bad rows in both modes; the rejected CSV corrected
  and imported; duplicates updated; an SQL file; cancel; no worker. Then remove the scratch
  databases, test imports and own workers. The user signs in themself.
- [ ] **Step 5: Final review** with the executing skill's procedure, then one fix pass.
