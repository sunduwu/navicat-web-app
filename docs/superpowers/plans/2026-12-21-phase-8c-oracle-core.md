# Phase 8C: Oracle Driver (Core) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A real Oracle Database driver (PDO_OCI) for connecting, browsing, querying and editing rows, marked untested on a real server, with integration tests ready for the day a server exists.

**Architecture:** `OracleDriver` extends `AbstractPdoDriver` the way `SqlServerDriver` does, and advertises only core features, so the designer, object editor, export and import stay closed by the existing capability checks. Pure helpers (`OracleConnectDescriptor`, `OracleErrorClassifier`, `OracleSql`, `OracleValues`, `OracleStatementKind`) hold every decision that can be tested without a server. The SQL editor keeps Oracle's model: autocommit off, and anything left uncommitted is rolled back at the end of the run and reported.

**Tech Stack:** Laravel 12, PHP 8.2 (ZTS, dev PC), PDO_OCI, PHPUnit 11, Larastan level 8, Pint, Vue 3 + TS, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-20-phase-8c-oracle-core-design.md` (approved 2026-12-21, commit b5212d1)

## Global Constraints

- No Oracle server, no Instant Client on the dev PC: `pdo_oci` cannot load here. Nothing may need it loaded to pass Pint, Larastan, Unit, Feature or Vitest. Never reference `PDO::OCI_*` constants unguarded; use `defined('PDO::OCI_ATTR_CALL_TIMEOUT')`.
- Oracle 12.2 or later; older versions are refused with exactly: `Oracle 12.2 or later is required.`
- Core only. The driver does NOT advertise `SchemaEditing`, `ObjectEditing`, `DataExport`, `DataImport`, `ReadOnlySessions`, `Ssl`, `Explain`.
- TLS: Oracle offers `SslMode::Disable` only.
- UI label: "untested on a real server".
- Read-only refusal text: `Read-only mode runs SELECT statements only on Oracle.`
- Rolled-back text (Oracle runs): `Changes not committed in this run were rolled back: add COMMIT to keep them.`
- DDL note: `Oracle committed the earlier changes when it ran the DDL statement.`
- Status bar hint: `Oracle: changes need COMMIT`
- Empty string problem: `Oracle stores an empty string as NULL.`
- Service name / SID pattern: `^[A-Za-z][A-Za-z0-9_$#.\-]{0,127}$`
- Integration tests create only `DBSTUDIO_IT_*` tables; env keys `DB_IT_ORACLE_HOST`, `DB_IT_ORACLE_PORT`, `DB_IT_ORACLE_SERVICE`, `DB_IT_ORACLE_USERNAME`, `DB_IT_ORACLE_PASSWORD`.
- Never print, log or return credentials; connection errors are ours (by ORA code), never raw client text.
- No behaviour change for the six existing engines. No `prettier --write` on existing files. Commit only when the user asks.
- Pint: `vendor/bin/pint app tests routes database config/database-drivers.php config/database-connections.php bootstrap/app.php`
- Larastan: `php -d memory_limit=2G -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpstan analyse --no-progress`

## Review Focus

1. **A service name, SID or host that tries to inject into the connect descriptor** (`ORCL)(ADDRESS=(HOST=10.0.0.1)`, `x (SOURCE_ROUTE=yes)`, a newline, a quote) must be refused by the request and again by `OracleConnectDescriptor`. Test: `test_hostile_values_are_refused` (Task 3).
2. **Read-only bypasses**: a statement hidden behind comments (`/* x */ DROP TABLE t`), a PL/SQL block, `CALL`, `LOCK TABLE`, `ALTER SESSION`, `COMMIT`, `SELECT … FOR UPDATE` must all be refused or blocked. Test: `test_only_select_and_with_pass_the_read_only_guard` (Task 6).
3. **An UPDATE run without COMMIT** is rolled back at the end of the run, and the results say so in Oracle's words, also when the run failed or was cancelled midway. Tests: `test_an_open_oracle_transaction_is_detected` (Task 6) and the Vitest `oracle wording for a rolled-back run` (Task 9).
4. **A row edit that sets a column to ''** gets the empty-string warning, and a DATE edit is written through `TO_DATE` with the session mask. Tests: `test_empty_string_is_flagged` and `test_dates_are_written_with_the_session_masks` (Task 5).
5. **A PL/SQL unit containing `;` inside strings, `q'[…;…]'` or nested blocks, ended by a `/` line**, is one statement that keeps its final `;`, while plain SQL loses its `;`. Test: `test_oracle_plsql_units_end_at_a_slash_line` (Task 4).

---

### Task 1: Engine catalogue, "untested" label, dialog note

**Files:**
- Modify: `app/Enums/DatabaseType.php`, `app/Services/Database/EngineCatalog.php`, `resources/js/types/*` (the engine type the dialog uses), `resources/js/components/dialogs/ConnectionDialog.vue`, `resources/js/components/workspace/tabs/WelcomeTab.vue`
- Test: `tests/Feature/` (the existing engine catalogue test, or a new `tests/Feature/Connections/OracleCatalogueTest.php`), `resources/js/components/dialogs/ConnectionDialog.spec.ts`

**Interfaces:**
- Produces: `DatabaseType::verifiedOnRealServer(): bool` (false only for Oracle); catalogue entry key `verified: bool`; TS engine field `verified: boolean`.

- [ ] **Step 1: Failing tests.** Feature: the Oracle catalogue entry has `requiredExtension === 'pdo_oci'`, `sslModes === ['disable']`, `verified === false`; every other engine has `verified === true`. Vitest: with an available Oracle engine (`verified: false`), the engine option text contains `untested on a real server`, and selecting Oracle shows a note containing `untested on a real server`.
- [ ] **Step 2: Run them; expect FAIL** (`pdo_oci` vs `oci8`, missing key).
- [ ] **Step 3: Implement.** `requiredExtension()` Oracle → `'pdo_oci'`; `sslModes()` Oracle → `[SslMode::Disable]`; add `verifiedOnRealServer()`; add `'verified'` to `describe()` and its phpdoc shapes; dialog: append ` — untested on a real server` to the option label and show a one-line note under the engine select when `!engine.verified`; Welcome tab phase 8 → done, detail `'8A, 8B, 8C (Oracle core, untested on a real server)'`.
- [ ] **Step 4: Run Feature + Vitest for these files; expect PASS.** Also `npx vue-tsc --noEmit`.

### Task 2: Service name or SID, stored as a connection option

**Ruling (plan):** the spec said the choice lives in the profile's "existing additional parameters", but profiles store none (`ConnectionConfig::$options` exists, no column). Add one nullable JSON column `options` (CLAUDE.md §4 "Additional Parameters"); only `oracle_connect_by` is accepted now.

**Files:**
- Create: `database/migrations/2026_12_21_000100_add_options_to_connection_profiles.php`
- Modify: `app/Models/ConnectionProfile.php` (cast `options` → array), `app/Http/Requests/Connections/ConnectionSettingsRequest.php`, `app/Services/Database/ConnectionProfileService.php`, `app/Services/Database/ConnectionConfigFactory.php`, `app/Http/Presenters/ConnectionProfilePresenter.php`, `resources/js/components/dialogs/ConnectionDialog.vue`, its TS types/service
- Test: `tests/Feature/Connections/OracleConnectionSettingsTest.php`, `ConnectionDialog.spec.ts`

**Interfaces:**
- Produces: request field `oracle_connect_by` (`service` | `sid`, Oracle only, default `service`); `ConnectionConfig->options['oracle_connect_by']`; presenter field `oracleConnectBy`.

- [ ] **Step 1: Failing tests.** Feature: an Oracle profile saved with `database: 'ORCLPDB1'` and `oracle_connect_by: 'sid'` round-trips (presenter shows `oracleConnectBy: 'sid'`, the config factory puts it in `options`); `oracle_connect_by` on a non-Oracle profile → 422; an Oracle `database` of `ORCL)(ADDRESS=(HOST=x)` → 422 on `database`; an empty Oracle database → 422 (Oracle needs a service). Vitest: for Oracle the database field is labelled `Service name` and a "Connect by" select (Service name / SID) is shown and sent.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.** Migration adds `options` json nullable. Request: for Oracle, `database` is `required|regex:` the Global Constraints pattern; `oracle_connect_by` `nullable|in:service,sid` and `prohibited` for other types. Factory passes `options: ['oracle_connect_by' => …]` for Oracle only.
- [ ] **Step 4: Run; expect PASS.** Migrate the dev app DB only after a copy (as in 8B), and only if a browser check is done.

### Task 3: Connect descriptor and error classification

**Files:**
- Create: `app/Drivers/Oracle/OracleConnectDescriptor.php`, `app/Drivers/Oracle/OracleErrorClassifier.php`
- Test: `tests/Unit/Drivers/Oracle/OracleConnectDescriptorTest.php`, `tests/Unit/Drivers/Oracle/OracleErrorClassifierTest.php`

**Interfaces:**
- Produces:
  - `OracleConnectDescriptor::build(string $host, int $port, string $name, bool $sid, int $timeoutSeconds): string`. It throws `InvalidArgumentException` on a bad value.
  - `OracleConnectDescriptor::dsn(string $descriptor): string`, which returns `oci:dbname=<descriptor>;charset=AL32UTF8`.
  - `OracleErrorClassifier::oraCode(string $message): ?int` and `OracleErrorClassifier::connectException(PDOException $e): DatabaseConnectionException`.

- [ ] **Step 1: Failing tests.**
  - `test_builds_a_service_descriptor`: `build('10.0.0.5', 1521, 'ORCLPDB1', false, 5)` gives exactly `(DESCRIPTION=(CONNECT_TIMEOUT=5)(TRANSPORT_CONNECT_TIMEOUT=5)(RETRY_COUNT=0)(ADDRESS=(PROTOCOL=TCP)(HOST=10.0.0.5)(PORT=1521))(CONNECT_DATA=(SERVICE_NAME=ORCLPDB1)))`.
  - `test_builds_a_sid_descriptor` gives `…(CONNECT_DATA=(SID=ORCL))`.
  - `test_ipv6_hosts_are_accepted`: `::1` and `fd00::5` are kept bare.
  - `test_hostile_values_are_refused`, data provider. For the name: `ORCL)(ADDRESS=(HOST=x)`, `a b`, `a=b`, `"a"`, `'a'`, `a\nb`, the empty string, and 129 characters. For the host: `h)(x`, `h=1`, `h h`, `-o`. A port outside 1..65535 is refused too.
  - Classifier: ORA-01017 → authentication failed; ORA-12514 and ORA-12505 → "service or SID not found"; ORA-12541, ORA-12170 and ORA-12543 → unreachable; ORA-28000 → account locked; ORA-28001 → password expired. Any other code → generic connection failed. No message contains the raw driver text, the password or the descriptor.
- [ ] **Step 2: Run; expect FAIL** (classes missing).
- [ ] **Step 3: Implement.**
  - Host: allow an IP literal, or a hostname matching `^[A-Za-z0-9.\-]{1,253}$` that does not start with `-`.
  - Name: the Global Constraints pattern.
  - Use the existing exception classes the PostgreSQL and SQL Server drivers already throw for these cases. Mirror `SqlServerDriver::classifyConnectError` for the class names.
- [ ] **Step 4: Run; expect PASS.**

### Task 4: Oracle SQL dialect in the splitter

**Files:**
- Modify: `app/Support/Sql/SqlDialect.php`, `app/Support/Sql/SqlSplitter.php`
- Test: `tests/Unit/Support/Sql/SqlSplitterTest.php`

**Interfaces:**
- Produces: `SqlDialect` flags `qQuotes: bool`, `slashTerminatedUnits: bool`, `stripTrailingSemicolon: bool`; `SqlDialect::for(DatabaseType::Oracle)` sets all three plus `compoundObjects: ['PROCEDURE','FUNCTION','PACKAGE','TRIGGER','TYPE']` and `anonymousBlocks: true`.

- [ ] **Step 1: Failing tests.**
  - `test_oracle_sql_statements_lose_their_semicolon`: `"SELECT 1 FROM dual;\nUPDATE t SET a = 1;"` → `['SELECT 1 FROM dual', 'UPDATE t SET a = 1']`.
  - `test_oracle_plsql_units_end_at_a_slash_line`: a `CREATE OR REPLACE PROCEDURE p AS BEGIN x := 'a;b'; y := q'[c;d]'; BEGIN NULL; END; END;` unit, then a `/` line, then `SELECT 1 FROM dual;` gives two statements. The first keeps its final `END;`; the second is `SELECT 1 FROM dual`.
  - `test_oracle_anonymous_block_without_slash_runs_to_the_end`: `BEGIN NULL; END;` with no `/` gives one statement, `BEGIN NULL; END;`.
  - `test_oracle_q_quotes_with_other_delimiters`: `q'{a;b}'`, `q'<a;b>'`, `q'!a;b!'` do not split.
  - `test_a_slash_inside_a_line_is_not_a_terminator`: `SELECT 4 / 2 FROM dual;` stays one statement.
  - Existing dialect tests stay green.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.**
  - The flags go in `SqlDialect`.
  - `SqlSplitter`:
    - `q'X…X'` (`X` is one of `[ { < (` or any non-space character, with the matching closer) is a string.
    - Once a compound object or anonymous block opens, the unit ends only at a line holding nothing but `/` (surrounding whitespace allowed) or at the end of the input; the `/` line is not part of any statement.
    - With `stripTrailingSemicolon`, a non-unit statement's final `;` is removed.
    - `leadingWords` must keep working for Oracle (Task 6 uses it).
- [ ] **Step 4: Run the whole `SqlSplitterTest`; expect PASS.**

### Task 5: Oracle values (types, literals, read-only reasons, edits)

**Files:**
- Create: `app/Drivers/Oracle/OracleValues.php`
- Test: `tests/Unit/Drivers/Oracle/OracleValuesTest.php`

**Interfaces:**
- Produces:
  - `OracleValues::readOnlyReason(string $dataType, bool $identityAlways): ?string`
  - `OracleValues::emptyStringProblem(DataColumn $column, string $value): ?string`
  - `OracleValues::writeExpression(string $dataType, string $placeholder): string`
  - `OracleValues::literal(bool|int|float|string|null $value): string`
  - `OracleValues::SESSION_NLS`: the `ALTER SESSION` statement from spec §2, as one string constant.

- [ ] **Step 1: Failing tests.**
  - `test_dates_are_written_with_the_session_masks`:
    - `DATE` gives `TO_DATE(:p, 'YYYY-MM-DD HH24:MI:SS')`.
    - `TIMESTAMP(6)` gives `TO_TIMESTAMP(:p, 'YYYY-MM-DD HH24:MI:SS.FF6')`.
    - `TIMESTAMP(6) WITH TIME ZONE` gives `TO_TIMESTAMP_TZ(:p, 'YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM')`.
    - `VARCHAR2(20)` gives `:p` unchanged.
  - `test_unsupported_types_are_read_only`: `LONG`, `LONG RAW`, `BFILE`, `XMLTYPE`, `SDO_GEOMETRY`, `ROWID`, `UROWID`, `INTERVAL DAY(2) TO SECOND(6)` and an object type `MDSYS.X` each get a reason. `NUMBER(10)`, `VARCHAR2(5)`, `CLOB`, `BLOB`, `RAW(16)` and `DATE` get null. A column with `GENERATED ALWAYS` identity (`$identityAlways = true`) gets a reason.
  - `test_empty_string_is_flagged`:
    - `''` on a nullable `VARCHAR2` gives `Oracle stores an empty string as NULL.`
    - On a NOT NULL `VARCHAR2` it gives the same text.
    - `'a'` gives null.
  - `test_literals`: `O'Brien` gives `'O''Brien'`, null gives `NULL`, true gives `1`.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement** as static pure methods.
- [ ] **Step 4: Run; expect PASS.**

### Task 6: OracleDriver — connection, statements, read-only, transactions, cancel

**Files:**
- Create: `app/Drivers/Oracle/OracleDriver.php`, `app/Drivers/Oracle/OracleStatementKind.php`
- Modify: `app/Providers/DatabaseDriverServiceProvider.php` (register it), `config/database-drivers.php` if drivers are listed there
- Test: `tests/Unit/Drivers/Oracle/OracleStatementKindTest.php`, `tests/Unit/Drivers/Oracle/OracleDriverTest.php` (no PDO needed: static and pure parts plus capabilities), `tests/Feature/Database/OracleCoreOnlyTest.php`

**Interfaces:**
- Consumes: Tasks 3–5.
- Produces:
  - `OracleDriver::ensureVersion(string $version): void`. It throws `ConnectionFailedException('Oracle 12.2 or later is required.')`.
  - `OracleStatementKind::of(string $sql): string`, which returns one of `select|dml|ddl|plsql|transaction|other`, using `SqlSplitter::leadingWords`.
  - `OracleStatementKind::readOnlyRefusal(string $sql): ?string`.
  - `OracleDriver::OPEN_TRANSACTION_SQL = 'SELECT DBMS_TRANSACTION.LOCAL_TRANSACTION_ID FROM dual'`.

- [ ] **Step 1: Failing tests.**
  - `test_only_select_and_with_pass_the_read_only_guard`:
    - These pass (return null): `SELECT 1 FROM dual`, `-- c\nSELECT 1 FROM dual`, `WITH x AS (SELECT 1 a FROM dual) SELECT a FROM x`.
    - These are refused with the exact Global Constraints text: `/* x */ DROP TABLE t`, `BEGIN NULL; END;`, `DECLARE x NUMBER; BEGIN NULL; END;`, `CALL p()`, `EXEC p`, `LOCK TABLE t IN EXCLUSIVE MODE`, `ALTER SESSION SET x = 1`, `COMMIT`, `GRANT SELECT ON t TO u`, `UPDATE t SET a = 1`, `MERGE INTO t …`, `CREATE TABLE t (a NUMBER)`.
  - `test_statement_kinds`:
    - `UPDATE`, `INSERT`, `DELETE`, `MERGE` → `dml`.
    - `CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME`, `GRANT`, `REVOKE`, `COMMENT` → `ddl`.
    - `BEGIN`, `DECLARE` → `plsql`.
    - `COMMIT`, `ROLLBACK`, `SAVEPOINT`, `SET TRANSACTION` → `transaction`.
    - `SELECT`, `WITH` → `select`.
  - `test_version_gate`: `12.1.0.2.0` throws with the exact text; `12.2.0.1.0`, `19.3.0.0.0` and `23.4.0.24.05` pass.
  - `test_capabilities_are_core_only`: `(new OracleDriver)->capabilities()` supports `Schemas`, `Transactions`, `Savepoints`, `RecordEditing`, `StoredProcedures`, `StoredFunctions`, `Triggers`, `MaterializedViews`. It does not support `SchemaEditing`, `ObjectEditing`, `DataExport`, `DataImport`, `ReadOnlySessions`, `Ssl`, `TransactionalDdl`, `MultipleDatabases`. `QueryCancellation` is absent before a connection.
  - Feature `OracleCoreOnlyTest`: for an Oracle profile (the driver replaced by a test double that reports Oracle's capabilities), the designer apply, the object save, an export start and an import start each return the existing "not supported for this engine" response. No SQL reaches the double.
  - `test_an_open_oracle_transaction_is_detected`: a test subclass overrides `select()` to return `[['LOCAL_TRANSACTION_ID' => '5.3.1234']]` and then `[['LOCAL_TRANSACTION_ID' => null]]`; `inTransaction()` gives true, then false.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement `OracleDriver extends AbstractPdoDriver`** (model: `SqlServerDriver`).
  - **Connecting:**
    - `createPdo` runs a bounded TCP probe first (like `PostgreSqlDriver`). Through a tunnel, use the `TunnelEndpoint` address and port.
    - Build `OracleConnectDescriptor::build(…, $config->options['oracle_connect_by'] === 'sid', $connectTimeout)`.
    - PDO attributes: `ERRMODE_EXCEPTION`, `ATTR_AUTOCOMMIT => false`, `ATTR_CASE => CASE_UPPER`. If `defined('PDO::OCI_ATTR_CALL_TIMEOUT')`, set the call timeout in ms from the query timeout.
  - **`afterConnect`:**
    - Run `OracleValues::SESSION_NLS`.
    - Read `version_full` from `product_component_version`, falling back to `version`, then call `ensureVersion`.
    - Read `SYS_CONTEXT('USERENV','CURRENT_SCHEMA')`, `SERVICE_NAME` and `SID`.
    - Try `SELECT serial# FROM v$session WHERE sid = :sid`; cancel is available only when that works and the version is 18 or later.
  - **Statements:**
    - `beginStatement` in read-only mode: if `OracleStatementKind::readOnlyRefusal()` returns a message, throw it as the existing query error type; otherwise run `SET TRANSACTION READ ONLY`.
    - `endStatement` in read-only mode: `ROLLBACK`.
  - **`executeQuery` override:**
    - Track `$pendingDml`: set after a successful `dml` (and `plsql`), cleared after `transaction` COMMIT/ROLLBACK.
    - When a `ddl` statement succeeds while `$pendingDml` is set, append the DDL note to the result's messages and clear the flag.
    - On a PL/SQL compile warning (ORA-24344, or a success whose `ALL_ERRORS` holds rows for the object just created), throw a query error whose message lists `line:position text` from `ALL_ERRORS`.
  - **Transactions and cancel:**
    - `inTransaction()` runs `OPEN_TRANSACTION_SQL` (non-null means open).
    - `rollBackTransaction()` stays inherited.
    - `cancelSession`: open a second connection with the same config and run `ALTER SYSTEM CANCEL SQL '<sid>, <serial>'` with integers only. Return false on any error.
  - **Records and editing:**
    - `columnReadOnlyReason` and `valueProblem` use `OracleValues`.
    - `literal` uses `OracleValues::literal`.
    - `rowChangeValue` uses `OracleValues::writeExpression`.
  - **Closed features:** every editor, export and import method the base would run (`planTableChange`, `applySchemaPlan`, `planObjectSave`, `applyObjectPlan`, `planMaintenance`, `streamTable`, `streamQuery`, `beginImport`, `insertRows`, …) throws `UnsupportedFeatureException::feature(DatabaseType::Oracle, <feature>)`.
  - Register in the service provider.
- [ ] **Step 4: Run; expect PASS.** Larastan must pass without `pdo_oci`.

### Task 7: Metadata (explorer)

**Files:**
- Create: `app/Drivers/Oracle/OracleMetadata.php` (trait used by `OracleDriver`)
- Test: `tests/Unit/Drivers/Oracle/OracleMetadataTest.php`

**Interfaces:**
- Consumes: `AbstractPdoDriver::select()`.
- Produces: the `SchemaIntrospectorInterface` methods. `getDatabases()` returns one entry, the service name. `getSchemas()` marks `ORACLE_MAINTAINED='Y'` as system. `getTables()` lists tables, views and MVs as `TableInfo` with kinds `Table|View|MaterializedView`. `getColumns`, `getIndexes`, `getForeignKeys`, `getRoutines` (standalone PROCEDURE/FUNCTION, invalid flagged), `getTriggers`, `getRoutineDefinition`, `getTriggerDefinition`.
- **Ruling (plan):** the explorer reads definitions for routines and triggers only (`ExplorerCatalog::definition`), so views and MVs get no definition in 8C. The spec's mention of view definitions is out of scope for the shared explorer.

- [ ] **Step 1: Failing tests.** A test subclass of `OracleDriver` overrides `select()` to record `[sql, params]` and return canned rows. The tests check that:
  - every query uses `?` or `:name` parameters for schema and object names, and never interpolates them;
  - `getTables('ORCLPDB1', 'HR')` excludes recycle-bin rows (`DROPPED = 'YES'` in the SQL), and maps a `MATERIALIZED VIEW` row to `DatabaseObjectType::MaterializedView` and `NUM_ROWS` to `rowEstimate`;
  - hidden and virtual columns are flagged hidden and generated;
  - `getRoutineDefinition` falls back to `ALL_SOURCE` text when `DBMS_METADATA.GET_DDL` throws ORA-31603;
  - `getSchemas` marks `SYS` (`ORACLE_MAINTAINED = 'Y'`) as system.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement** the dictionary queries in spec §3: `ALL_*` views, exact-case identifiers, the CLOB definition read through `stream_get_contents` and capped like the other drivers.
- [ ] **Step 4: Run; expect PASS.**

### Task 8: Data grid: paging, filters, search, editing

**Files:**
- Create: `app/Drivers/Oracle/OracleSql.php`
- Modify: `app/Drivers/Oracle/OracleDriver.php` (`pagedSql`, `qualifiedTableName`, `textExpression`, `selectExpression`, LOB reading)
- Test: `tests/Unit/Drivers/Oracle/OracleSqlTest.php`

**Interfaces:**
- Produces: `OracleSql::paged(string $query, string $order, int $limit, int $offset): array{sql: string, bindings: list<int>}`, which gives `… ORDER BY <order> OFFSET ? ROWS FETCH NEXT ? ROWS ONLY` with `[offset, limit]`. `OracleSql::caseInsensitiveLike(string $quotedColumn): string` gives `UPPER(<col>) LIKE UPPER(?) ESCAPE '\'`.

- [ ] **Step 1: Failing tests.**
  - The paged SQL text and bindings are exact.
  - With no key and no sort, the order falls back to `ROWID`.
  - Search uses `UPPER … LIKE … ESCAPE '\'`, with `%` and `_` escaped literally (the shared escaping helper).
  - A LOB stream longer than the large-value cap comes back truncated and marked read-only.
  - `qualifiedTableName(new TableReference('ORCLPDB1', 'HR', 'Emp'))` gives `"HR"."Emp"`.
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement**, reusing the base `tableSelect`. Override only the dialect pieces. The row key rule is unchanged (primary key, else a NOT NULL unique key; never ROWID for edits).
- [ ] **Step 4: Run; expect PASS.**

### Task 9: SQL editor wording for Oracle

**Files:**
- Modify: `resources/js/components/editor/QueryResults.vue` (it needs the connection's engine type: pass it as a prop from its parent), the editor's status bar component
- Test: `resources/js/components/editor/QueryResults.spec.ts`, the status bar spec

- [ ] **Step 1: Failing Vitest.**
  - `oracle wording for a rolled-back run`: with `engine: 'oracle'` and `transactionRolledBack: true`, the text is exactly `Changes not committed in this run were rolled back: add COMMIT to keep them.`
  - The other engines keep `A transaction left open by the script was rolled back`.
  - The status bar shows `Oracle: changes need COMMIT` for an Oracle tab only.
  - A statement message containing the DDL note is shown (messages already render; assert it).
- [ ] **Step 2: Run; expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run Vitest, vue-tsc, `npm run build`; expect PASS.**

### Task 10: Ready-to-run integration tests, docs, all checks

**Files:**
- Create: `tests/Integration/Drivers/OracleDriverTest.php`, `docs/phase-8c-oracle.md`
- Modify: `.env.example` (the `DB_IT_ORACLE_*` comment lines), `README.md`, `app/Drivers/README.md`

- [ ] **Step 1: Write `OracleDriverTest extends NetworkDriverIntegrationTestCase`.**
  - `setUp` skips with `Oracle test server not configured: set DB_IT_ORACLE_* in .env.testing.` when `DB_IT_ORACLE_HOST` is empty or `pdo_oci` is not loaded.
  - The fixture creates only `DBSTUDIO_IT_*` tables in the login's schema, and drops them with a guard that refuses any other name.
  - The base contract tests that assume autocommit (`test_user_transactions_commit_and_roll_back`, `test_read_only_statements_cannot_open_a_transaction`) are overridden for Oracle's COMMIT model. Each override has an assertion that would fail on a real server if the design were wrong (DML invisible to a second connection until COMMIT; a run left open is rolled back).
  - Oracle-specific tests:
    - an empty string reads back as NULL;
    - a PL/SQL compile error is a failure that lists `ALL_ERRORS`;
    - DDL after DML adds the note;
    - the version gate passes;
    - a 19-digit NUMBER key round-trips through an edit.
- [ ] **Step 2: Run `--filter OracleDriverTest`; expect every test SKIPPED with the message above.**
- [ ] **Step 3: Docs.**
  - `docs/phase-8c-oracle.md`: what works; that it is untested on a real server, and how to run the ready tests; Instant Client setup on Windows and Linux; `pdo_oci` being PECL from PHP 8.4; and every limit in spec "Known limits".
  - READMEs: status and a Phase 8C bullet.
  - `.env.example`: the variables.
- [ ] **Step 4: All checks.**
  - Pint, Larastan.
  - `php -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpunit --testsuite Unit,Feature`.
  - Vitest, vue-tsc, build.
  - The full Integration suite, in the background (needs the user's servers; unchanged engines must stay green; Oracle skips).
  - Expected: all green; Oracle integration skipped.
- [ ] **Step 5: Browser.** Only what this PC can show: the dialog lists Oracle as `PHP extension pdo_oci missing` and the label is visible. Nothing more can be shown here; say so.
