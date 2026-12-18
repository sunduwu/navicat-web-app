# Phase 8A — SQL Server driver and SSL certificates Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Microsoft SQL Server driver with the same reach as the PostgreSQL driver, and certificate-based TLS (CA, client certificate and key) for PostgreSQL, MySQL and MariaDB.

**Architecture:** `SQLServer\SqlServerDriver` extends `Pdo\AbstractPdoDriver` and, like `PostgreSqlDriver`, splits its optional abilities into traits (`SqlServerSchemaEditing`, `SqlServerObjectEditing`, `SqlServerRowExport`, `SqlServerRowImport`) plus a `SqlServerSchemaGenerator`. Certificates are stored encrypted on `connection_profiles`, carried as PEM content in `SslConfig`, and written to temporary files only for the duration of a connect by `TlsFiles`. T-SQL scripts are split on `GO` lines by a new `SqlDialect` flag.

**Tech Stack:** Laravel 12, PHP 8.2 (XAMPP, ZTS x64), `pdo_sqlsrv` 5.12.0 over ODBC Driver 17, SQL Server 2022 Express, PHPUnit 11, Larastan 8, Pint, Vue 3 + TypeScript, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-18-phase-8a-sqlserver-ssl-design.md`

## Global Constraints

- PHP extensions per process, never in `php.ini`: `php -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 …`.
- SQL Server 2016 SP1 (13.0.4001) or later; older servers are refused.
- Tests create and drop only `dbstudio_it_*` databases and files; they never create logins.
- SQL Server test settings: `DB_IT_SQLSRV_HOST`, `DB_IT_SQLSRV_PORT`, `DB_IT_SQLSRV_USERNAME`, `DB_IT_SQLSRV_PASSWORD` in `.env.testing`; tests skip with a message when they are missing. TLS tests skip until `DB_IT_TLS_CA` is set.
- No new Composer or npm dependency.
- Certificates, keys and passwords never appear in responses, logs, exceptions, the jobs table or the audit log.
- Each PEM value is at most 65,536 bytes. A key with a passphrase is refused.
- SQL Server batches: at most 1,000 rows per `INSERT … VALUES` and 2,000 bound parameters per statement.
- Read-only user SQL on SQL Server is refused with: "SQL Server cannot run a statement in read-only mode. Running SQL here needs the Modify records or Modify schemas permission."
- Commit only when the user asks (user rule); tasks end uncommitted.
- MySQL 8 stays unverified.

## Review Focus

1. **Doomed transactions.** An error that leaves `XACT_STATE() = -1` during an import, a schema plan or a record change → the whole operation fails and nothing is kept; never "one bad row" with the rest committed. (Tasks 7, 8, 11)
2. **Text a `varchar` column cannot hold.** Characters outside the column collation's code page are silently stored as `?` by SQL Server → a bad row on import and a refusal on edit, for non-UTF-8 collations. (Tasks 6, 7, 11)
3. **`datetime` rounding.** `datetime` stores 1/300 s, `smalldatetime` minutes → a value that would change is refused. (Tasks 6, 11)
4. **Certificates leaking or staying on disk.** A connect that fails, times out or throws → no file left in `storage/app/private/tls`, no PEM text in the exception message, response or log. (Tasks 1, 2)
5. **`GO` that is not a separator.** `GO` inside a string, a `[bracketed]` name, a comment, or as an alias (`SELECT 1 AS go`) → not a batch end. (Task 5)

---

### Task 1: Certificate storage and validation

**Files:**
- Create: `database/migrations/2026_12_18_000100_add_ssl_certificates_to_connection_profiles.php`, `app/Services/Database/CertificateInspector.php`, `app/Data/Database/Connection/CertificateInfo.php`
- Modify: `app/Models/ConnectionProfile.php`, `app/Data/Database/Connection/SslConfig.php`, `app/Services/Database/ConnectionConfigFactory.php`, `app/Http/Requests/Connections/ConnectionSettingsRequest.php`, `app/Services/Database/ConnectionProfileService.php`, the connection presenter, `app/Drivers/README.md`
- Test: `tests/Feature/Connections/ConnectionCertificatesTest.php`, `tests/Unit/Database/CertificateInspectorTest.php`

**Interfaces:**
- Produces: `SslConfig(SslMode $mode = Prefer, ?string $ca = null, ?string $cert = null, ?string $key = null)` with `#[SensitiveParameter]` contents, `ca(): ?string`, `cert(): ?string`, `key(): ?string`, redacted `__debugInfo`, `__serialize` throws (as `SshTunnelConfig`). The old `*Path` properties are removed.
- Produces: `CertificateInspector::certificate(string $pem): CertificateInfo` (throws `InvalidArgumentException` with a user-safe message), `CertificateInspector::assertKey(string $keyPem, ?string $certPem): void`.
- Produces: `CertificateInfo(string $subject, string $issuer, CarbonImmutable $expiresAt, string $sha256)` with `toArray()`.
- Produces: API fields `sslCa`, `sslCert`, `sslKey` (absent = keep, `null` = remove, string = replace) and response fields `ssl: {ca: CertificateInfo|null, cert: CertificateInfo|null, hasKey: bool}`.

- [ ] **Step 1: Write failing tests.** `CertificateInspectorTest` generates a CA and a signed certificate with `openssl_pkey_new`/`openssl_csr_sign` in the test and asserts: subject/issuer/expiry/fingerprint are read; garbage, a private key given as certificate, and a 65,537-byte value are refused; a key that does not match the certificate is refused; an encrypted key (`openssl_pkey_export($key, $out, 'pass')`) is refused with "A key protected by a passphrase is not supported." `ConnectionCertificatesTest`: storing, keeping (field absent), replacing and removing each value; the stored columns are not the PEM text (encrypted); no response, audit entry or log line contains `BEGIN CERTIFICATE` or `PRIVATE KEY`; `connection.update` audit lists `ssl_ca` etc. as changed fields; duplicating a profile copies them; deleting removes them; `verify_ca` without a CA is a 422 naming the CA.
- [ ] **Step 2: Run them.** `php -d extension=zip vendor/bin/phpunit tests/Unit/Database/CertificateInspectorTest.php tests/Feature/Connections/ConnectionCertificatesTest.php` — Expected: FAIL (classes and columns missing).
- [ ] **Step 3: Implement.** Migration adds nullable `ssl_ca`, `ssl_cert`, `ssl_key` (text, `EncryptedCredential` cast, `$hidden`) and `ssl_meta` (json: the two `CertificateInfo` arrays and `hasKey`). The factory passes contents into `SslConfig`; `fromInput` takes the stored values of the profile being edited when a field is absent.
- [ ] **Step 4: Run the tests, then the whole Unit/Feature suite.** Expected: PASS.

### Task 2: TLS files and certificate modes for PostgreSQL, MySQL and MariaDB

**Files:**
- Create: `app/Drivers/Pdo/TlsFiles.php`, `scripts/tls/make-test-certificates.php`, `tests/Integration/Drivers/TlsIntegration.php`
- Modify: `app/Drivers/PostgreSQL/PostgreSqlDriver.php`, `app/Drivers/MySQL/MySqlDriver.php`, `ConnectionSettingsRequest::sslModes()`, `app/Services/Database/EngineCatalog.php`, `routes/console.php`, the prune command of exports or a new `tls:prune`
- Test: `tests/Unit/Drivers/TlsFilesTest.php`, `TlsIntegration` used by the PostgreSQL, MariaDB and MySQL driver tests

**Interfaces:**
- Consumes: `SslConfig` (Task 1).
- Produces: `TlsFiles::with(SslConfig $ssl, Closure $connect): mixed` — writes `ca`/`cert`/`key` to `storage/app/private/tls/<random>.pem`, calls `$connect(array{ca: ?string, cert: ?string, key: ?string} $paths)`, deletes the files in `finally`. `TlsFiles::prune(int $olderThanSeconds = 60): int`.
- Produces: `EngineCatalog::describe()` gains `sslModes: list<string>` and `sslFiles: bool` per engine; the request validates against the same list.

- [ ] **Step 1: Write failing tests.** `TlsFilesTest`: files exist during the closure and are gone after it, also when the closure throws; nothing is written when the config has no content; `prune` removes only files older than the limit. `TlsIntegration` (skips unless `DB_IT_TLS_CA`): for each offered mode, a connection with the test CA succeeds and reports encryption; `verify_ca` with a different CA fails with a TLS error; `verify_full` with a host name not in the certificate fails; afterwards `storage/app/private/tls` is empty.
- [ ] **Step 2: Run them.** Unit Expected: FAIL. Integration Expected: SKIPPED with "DB_IT_TLS_CA is not set" until the user installs the test certificates.
- [ ] **Step 3: Implement.** PostgreSQL: `sslmode` from the mode, `sslrootcert`/`sslcert`/`sslkey` DSN keys from the paths. MySQL/MariaDB: `PDO::MYSQL_ATTR_SSL_CA/CERT/KEY`, `MYSQL_ATTR_SSL_VERIFY_SERVER_CERT` true for verify modes; offer `verify_full` on MySQL/MariaDB only if the integration test proves hostname checking, otherwise remove it from the list and say so in the docs. `make-test-certificates.php <dir> <hostname>` writes `ca.pem`, `ca.key`, `server.pem`, `server.key`, `wrong-ca.pem` outside the repository and prints the server settings to add (no secrets printed).
- [ ] **Step 4: Run.** Unit Expected: PASS; integration PASS once the certificates are installed, else SKIPPED.

### Task 3: SSL section of the connection dialog

**Files:**
- Modify: `resources/js/components/dialogs/ConnectionDialog.vue`, `resources/js/types/*` (connection types), `resources/js/services/*` (connection API payload)
- Test: `resources/js/components/dialogs/ConnectionDialog.spec.ts`

**Interfaces:**
- Consumes: `sslModes`, `sslFiles` from the engine catalogue; `ssl` metadata in the profile (Task 1–2).

- [ ] **Step 1: Write failing specs:** the mode list comes from the engine; choosing a file sends its text as `sslCa`/`sslCert`/`sslKey`; a stored certificate shows "subject · expires <date>" with Remove (sends `null`); an untouched field is not sent; SQL Server shows no file choosers and explains the system trust store; the "arrive in Phase 8" note mentions only SSH tunnels.
- [ ] **Step 2:** `npx vitest run resources/js/components/dialogs/ConnectionDialog.spec.ts` — Expected: FAIL.
- [ ] **Step 3: Implement** with a short explanation per mode (prefer: encrypts if the server offers it, checks nothing; require: always encrypts, checks nothing; verify CA: checks the certificate was signed by the CA; verify full: also checks the host name).
- [ ] **Step 4:** specs PASS; `npx vue-tsc --noEmit` clean.

### Task 4: SQL Server connection, sessions and statements

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerDriver.php`, `tests/Integration/Drivers/SqlServerDriverTest.php`
- Modify: `config/database-connections.php` (driver map), `app/Services/Database/EngineCatalog.php`, `ConnectionSettingsRequest`, `app/Enums/DatabaseType.php` (`plannedPhase`, extension name `pdo_sqlsrv`), `.env.example`, `phpunit.xml`/test docs, `.claude/launch.json` (add the extension to `dbstudio-pgsql`)

**Interfaces:**
- Produces: `SqlServerDriver extends AbstractPdoDriver`, `type(): DatabaseType::SQLServer`, capabilities `Schemas, MultipleDatabases, Transactions, TransactionalDdl, Savepoints, StoredProcedures, StoredFunctions, Triggers, Ssl` plus `QueryCancellation` only when `HAS_PERMS_BY_NAME(NULL, NULL, 'ALTER ANY CONNECTION') = 1`; the feature flags of Tasks 7–11 are added by those tasks.
- Produces: `SqlServerDriver::ensureVersion(string $productVersion): void` (refuses < 13.0.4001).

- [ ] **Step 1: Write the failing driver test.** `SqlServerDriverTest extends NetworkDriverIntegrationTestCase` (env prefix `DB_IT_SQLSRV`, extension `pdo_sqlsrv`), fixture database `dbstudio_it_<random>` created and dropped with a separate admin connection, `slowStatement()` = `WAITFOR DELAY '00:00:30'`. Override `test_read_only_mode_blocks_writes_and_ddl_then_restores` to assert the exact refusal message of the Global Constraints. Add: several result sets from one batch come back as one result per set; a `money` and a `bigint` above 2^53 come back as exact text; error 18456 is `AuthenticationFailedException`; the message has no `[Microsoft]` prefix; an open transaction left by a run is rolled back; a 12.x version string is refused (unit-level via `ensureVersion`).
- [ ] **Step 2: Run** `php -d extension=pdo_sqlsrv_82_ts_x64 -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit --testsuite Integration --filter SqlServerDriverTest` — Expected: FAIL (class missing) or SKIPPED until the user has created the login (then FAIL).
- [ ] **Step 3: Implement** the connection of spec §1 (DSN, attributes, session `SET` line, TLS keywords of spec §8, error map, cleaned messages, `@@SPID` session id, `KILL` cancel), §2 (read-only refusal for user SQL; `getTableData` and counts run without the flag) and §3's execution part (all result sets via `nextRowset()`, row counts, `maxRows + 1`, timeout `SQLSRV_ATTR_QUERY_TIMEOUT`, `@@TRANCOUNT` rollback). `getTableData` pages with `OFFSET ? ROWS FETCH NEXT ? ROWS ONLY` and `ORDER BY (SELECT NULL)` when there is no sort. `PRINT` messages are returned as result messages if `pdo_sqlsrv` exposes them (check `errorInfo` after each rowset), else the docs list it as a limit. Explain: try `SET SHOWPLAN_XML ON`; report the `Explain` feature only if a test proves it. TLS: a new SQL Server profile defaults to `require`, a stored `prefer` connects as `require` (spec §8).
- [ ] **Step 4: Run** the driver test. Expected: PASS for connection, query, pagination, errors, cancellation; the inherited schema/record tests are marked skipped by this class until Tasks 7–8 (`markTestSkipped('Task 7')` in an override, removed by that task).

### Task 5: T-SQL batches (`GO`) and the editor

**Files:**
- Modify: `app/Support/Sql/SqlDialect.php` (new `public bool $goBatches = false`, set for SQL Server), `app/Support/Sql/SqlSplitter.php`, `resources/js/editor/sqlAnalysis.ts` (`statementBounds` for `sqlsrv`, `keywordsFor('sqlsrv')`)
- Test: `tests/Unit/Support/Sql/SqlSplitterTest.php`, `tests/Unit/Support/Sql/SqlFileReaderTest.php`, `resources/js/editor/sqlAnalysis.spec.ts`

**Interfaces:**
- Produces: with `goBatches`, `split()`/`splitPart()` end a statement only at a line whose only token is `GO` (any case) optionally followed by a count; `GO 3` yields the batch three times; semicolons do not split. `SqlStatement` keeps line/column of the batch.

- [ ] **Step 1: Write failing tests:** `"SELECT 1; SELECT 2\nGO\nSELECT 3"` → 2 statements, the first holding both selects; `GO` inside `'…'`, `N'…'`, `[GO]`, `-- GO`, `/* \nGO\n */`, and `SELECT 1 AS go` → no split; `GO 2` → the batch twice; a trailing `GO` adds no empty batch; the editor's `statementBounds` for `sqlsrv` returns the batch around the cursor.
- [ ] **Step 2:** run the two PHPUnit files and the spec — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4:** PASS, and the existing splitter tests for the other engines still PASS.

### Task 6: Introspection and values

**Files:**
- Modify: `app/Drivers/SQLServer/SqlServerDriver.php`, `app/Drivers/Pdo/PdoValueConverter.php` (or a `SqlServerValueConverter` if the native types need it)
- Test: `SqlServerDriverTest`

**Interfaces:**
- Produces: the `SchemaIntrospectorInterface` methods per spec §4; native type names from `sys.types` (e.g. `nvarchar(50)`, `datetime2(3)`, `decimal(12,2)`) in `ColumnInfo::dataType`; `ColumnInfo::collation` filled.
- Produces: `SqlServerDriver::codePageOf(string $collation): ?string` (null for `_UTF8` collations and for `n*` types), used by Tasks 7 and 11.

- [ ] **Step 1: Write failing tests:** the base metadata tests pass for SQL Server; system databases and schemas are flagged; identity, computed, default-constraint name and `MS_Description` are read; indexes report clustered/included/filter; an encrypted procedure returns "The definition is encrypted."; every type of the spec §5 table round-trips through `getTableData` as specified (`bit` → bool, `money` exact, `datetimeoffset` ISO with offset, `uniqueidentifier` text, `xml`/`geography` as text, `rowversion` binary).
- [ ] **Step 2:** run — Expected: FAIL.
- [ ] **Step 3: Implement** with three-part names (`[db].sys.objects`) quoted with `quoteIdentifier`.
- [ ] **Step 4:** PASS.

### Task 7: Record editing

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerValues.php` (checks shared with import: code page, `datetime` precision, `money` scale)
- Modify: `SqlServerDriver.php` (implements `RecordEditorInterface`, feature `RecordEditing`)
- Test: `SqlServerDriverTest`, `tests/Unit/Drivers/SqlServerValuesTest.php`

**Interfaces:**
- Produces: `SqlServerValues::check(string $value, ColumnInfo|ImportColumn $column): ?string` — null when the server keeps the value exactly, otherwise a reason (`“漢字” cannot be stored in a column with collation Latin1_General_CI_AS.`, `“2024-02-29 13:05:00.001” would be rounded by a datetime column.`).

- [ ] **Step 1: Write failing tests:** the base record tests pass (remove the Task 7 skip); text is bound as `nvarchar`; `SqlServerValuesTest` covers the code page check (CP1252 ok for `é`, refuses `漢`), `datetime` (.000/.003/.007 kept; .001 refused), `smalldatetime` seconds refused, `money` 5 places refused; an edit with such a value fails with that reason and changes nothing; an error that dooms the transaction rolls back the whole Apply.
- [ ] **Step 2:** run — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4:** PASS.

### Task 8: Table designer (schema editing)

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerSchemaGenerator.php`, `app/Drivers/SQLServer/SqlServerSchemaEditing.php`
- Modify: `SqlServerDriver.php` (feature `SchemaEditing`)
- Test: `SqlServerDriverTest` (base schema tests), `tests/Unit/Drivers/SqlServerSchemaGeneratorTest.php`

- [ ] **Step 1: Write failing tests:** the base schema-editing tests pass; generator unit tests for: add column with default → named constraint `DF_<table>_<column>`; type change drops and re-adds the default by its real name; rename via `EXEC sp_rename N'[s].[t].[c]', N'new', N'COLUMN'`; identity change refused with "SQL Server cannot change the identity of an existing column."; drop column with a default drops the constraint first; the whole plan in one transaction; a failing statement rolls everything back.
- [ ] **Step 2–4:** run (FAIL) → implement spec §6 → PASS.

### Task 9: Views, routines, triggers and maintenance

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerObjectEditing.php`
- Modify: `SqlServerDriver.php` (implements `ObjectEditorInterface`, feature `ObjectEditing`)
- Test: `SqlServerDriverTest` using `ObjectEditingIntegration` and `RoutineRunIntegration` (add SQL Server bodies to their fixtures)

- [ ] **Step 1: Write failing tests:** create/alter/drop of a view, procedure, scalar and table-valued function and trigger through `planObjectSave`/`applyObjectPlan` with `CREATE OR ALTER`; enable/disable trigger; run a procedure with parameters and two result sets; `UPDATE STATISTICS` and `ALTER INDEX ALL … REBUILD`; a routine run by a read-only user is refused (spec §2).
- [ ] **Step 2–4:** FAIL → implement → PASS.

### Task 10: Export

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerRowExport.php`
- Modify: `SqlServerDriver.php` (feature `DataExport`), `app/Services/Export/ExportService.php` (query export refused on SQL Server with a clear message), the export dialog (hide "Full Result…" when the driver cannot run read-only)
- Test: `SqlServerDriverTest` using `RowExportIntegration` and `SqlExportIntegration` (SQL Server fixtures), `tests/Feature/Exports/*` for the refusal

- [ ] **Step 1: Write failing tests:** streaming more rows than any cap; filter/sort/search/columns; rows by key; binary whole; exact values; `SNAPSHOT` used when allowed and a warning when not; `streamQuery` refused; SQL file: `CREATE TABLE` with identity, defaults, keys, indexes, foreign keys after the rows, `INSERT` batches ≤ 1,000 rows, `SET IDENTITY_INSERT`, `GO` between batches; that file restores into a second database through `SqlFileRunner`.
- [ ] **Step 2–4:** FAIL → implement → PASS.

### Task 11: Import

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerRowImport.php`
- Modify: `SqlServerDriver.php` (feature `DataImport`), `app/Services/Import/CellConverter.php` (SQL Server checks through `SqlServerValues`), `app/Services/Import/SqlFileRunner.php` (batches for SQL Server)
- Test: `SqlServerDriverTest` using `RowImportIntegration` (SQL Server fixture), `tests/Unit/Import/CellConverterTest.php`

- [ ] **Step 1: Write failing tests:** batches respect 1,000 rows and 2,000 parameters; report/keep/update duplicates with counts; a mapped identity column switches `IDENTITY_INSERT` on and off; a rejected row inside a batch is found row by row; a deadlock (1205) and a lock timeout (1222) fail the import; a doomed transaction (force one with a trigger that raises severity 16 after a `SET XACT_ABORT ON`) fails the import with 0 rows; code page, `datetime` and `money` checks give bad rows; an SQL file with `GO` runs batch by batch and stops at the first failing batch.
- [ ] **Step 2–4:** FAIL → implement → PASS.

### Task 12: Round trips, UI wiring, docs and checks

**Files:**
- Modify: `tests/Integration/Imports/RoundTripIntegrationTest.php` (SQL Server case), `resources/js/components/workspace/tabs/WelcomeTab.vue` (Phase 8 stays not done; mention 8A), `docs/phase-8a-sqlserver-ssl.md` (new), `README.md`, `app/Drivers/README.md`, `.env.example`
- Test: the whole suite

- [ ] **Step 1:** add the SQL Server round trip (every 7A format, the SQL export restored into a second database, 300,000 rows with memory growth under 32 MB). Run it: Expected PASS.
- [ ] **Step 2: Docs:** the setup steps for SQL Server and the TLS test certificates, the extension commands, modes per engine, and the spec's known limits.
- [ ] **Step 3:** `npm run build`, Unit + Feature, Integration (to the scratchpad file), Larastan, Pint, Vitest, vue-tsc. Expected: no failures; skips only those known and listed.
- [ ] **Step 4: Browser** on port 8001 with the worker (both with `-d extension=pdo_sqlsrv_82_ts_x64`): a SQL Server connection; explorer; a query with `GO` and two result sets; data edit; designer change; a procedure; export and import; a TLS connection with an uploaded CA if the user installed the certificates. The user signs in.
- [ ] **Step 5: Final review** with the executing skill's procedure, then one fix pass.
