# Phase 8C: Oracle Database driver (core) — design

Status: approved by the user, 2026-12-21. Branch `phase8c-oracle` (from main f9bf46b).

## Intent

Oracle Database is one of the engines CLAUDE.md §3 requires and the last piece of
roadmap Phase 8. The app already lists Oracle (label, port 1521, object types) but no
driver is registered, so the connection dialog shows it as "Phase 8".

This phase adds a real Oracle driver for the **core** of the app: connect, browse,
query and edit rows. It is built **without an Oracle server to test against** (the
user's choice), so it ships clearly marked as untested on a real server, with
integration tests ready to run the day a server is available.

## Decisions made with the user

- **No test server (option C).** There is no Oracle server, no Docker and no Oracle
  Instant Client on the development PC, and the disk is ~97% full. Build what can be
  built, test everything that can be tested without a server, and report Oracle as
  unverified on a real server (like MySQL 8). Do not ask the user to install Oracle.
- **PDO_OCI (approach A).** The driver extends the shared PDO base
  (`AbstractPdoDriver`), not native oci8.
- **Changes need COMMIT** in the SQL editor (Oracle's model), not autocommit like
  the other engines; uncommitted changes are rolled back at the end of the run and
  reported.
- **Core only.** Connection, explorer, SQL editor, data grid (browse and edit rows).
  The table designer, object editor, export and import stay unavailable for Oracle
  until a server exists to verify them.

## Approaches

| | Approach | Trade-off | Chosen |
|---|---|---|---|
| A | PDO_OCI on `AbstractPdoDriver` | Reuses the bounded cursor, result format, record-editing and run logic the six other engines already test; LOBs arrive as streams and PDO_OCI exposes little of OCI. | **Yes** — the least new code that can't be tested here. |
| B | Native oci8 with its own driver base | Oracle's recommended extension, better LOB/type handling; but cursors, results and editing would be written a second time, none of it testable here. | No |

Scope: "everything" (designer, object editor, import/export too) was weighed against
"core only". The user chose core only: less unverifiable code; the rest is a later
phase once a server exists.

## Goals

1. Add an Oracle connection profile (host, port, service name **or** SID, user,
   password, optional SSH tunnel) and test it.
2. Explorer: schemas (Oracle users), and per schema tables, views, materialized views,
   procedures, functions and triggers, with columns, indexes, foreign keys and
   read-only object definitions — the same depth as the other engines' Phase 3.
3. SQL editor: run statements and PL/SQL blocks, paged results, history, read-only
   mode as far as Oracle allows (see §5), cancel where the login is allowed to.
4. Data grid: server-side paging, sorting, filtering, search, count, and inline
   insert/update/delete with the existing SQL preview, on tables with a primary key or
   a NOT NULL unique key.
5. Oracle marked "untested on a real server" wherever an engine is chosen.
6. An integration test class that runs the shared driver contract against a real
   Oracle when `DB_IT_ORACLE_*` is set, and skips otherwise.

## Non-goals (8C)

- Table designer, object editor (views, routines, triggers, packages), maintenance,
  export (table and query results) and import for Oracle: the driver does not
  advertise `SchemaEditing`, `ObjectEditing`, `DataExport` or `DataImport`, so the app
  hides or refuses them as it does for any engine without them.
- Packages and sequences in the explorer (not listed for any engine yet).
- TLS (TCPS): it needs an Oracle wallet, which PDO_OCI's connection string cannot carry
  safely. Oracle offers only "disable"; the SSH tunnel is the encrypted path.
- EXPLAIN PLAN, DBMS_OUTPUT, REF CURSOR results, multiple result sets.
- Oracle versions before 12.2 (no `OFFSET … FETCH`, identity columns,
  `ORACLE_MAINTAINED`): refused at connect with a clear message.
- Installing Oracle, Instant Client or Docker on the development PC.

## Anti-goals (failures even if it "works")

- A UI that suggests Oracle was tested when it was not.
- A host, service name or SID that can inject into the Oracle connect descriptor
  (extra `ADDRESS`, `(SOURCE_ROUTE=…)`, another host) and get around the outbound
  network policy (CLAUDE.md §13 rules 6–7).
- "Read-only" that silently lets DDL or PL/SQL through (Oracle DDL commits on its own,
  even inside `SET TRANSACTION READ ONLY`).
- An edit that writes `''` believing it is an empty string: Oracle stores it as NULL.
- Any change in behaviour for the six existing engines.

## Constraints

- PHP 8.2 ZTS on the dev PC; CLAUDE.md targets 8.3+. `pdo_oci` is bundled up to PHP
  8.3 and moves to PECL in 8.4: document it. The extension needs Oracle Instant Client
  (`oci.dll` / `libclntsh`) on the PATH; without it PHP cannot load `pdo_oci` and the
  catalogue shows "PHP extension pdo_oci missing" — that is the state on the dev PC.
- Code must pass Larastan level 8 **without `pdo_oci` loaded**: do not reference
  `PDO::OCI_*` constants unguarded (use `defined()` or none at all).
- Never print or log credentials; connection errors are reworded (existing
  `toSafeException` path).
- Same conventions as earlier phases: Pint, strict types, driver-specific SQL in the
  driver, controllers untouched where possible.

## Design

### 1. Engine catalogue and dialog

- `DatabaseType::Oracle->requiredExtension()` becomes `pdo_oci` (was `oci8`).
- `DatabaseType::Oracle->sslModes()` becomes `[SslMode::Disable]` (was disable +
  prefer, which PDO_OCI cannot deliver).
- New `DatabaseType::verifiedOnRealServer(): bool` — false for Oracle only (MySQL is
  tested through MariaDB and keeps its existing documentation note). `EngineCatalog::describe()` adds
  `verified: bool`. The connection dialog shows "Oracle Database — untested on a real
  server" in the engine list and a one-line note under the engine select; the
  explorer's connection tooltip says the same.
- The **Database** field for Oracle becomes "Service name"; a new optional choice
  "Connect by: Service name | SID" is stored in the profile's existing additional
  parameters (`oracle_connect_by: service|sid`, default service). No migration.
- `WelcomeTab.vue`: phase 8 done ("8A, 8B, 8C (Oracle core, untested)").

### 2. Connecting (`OracleDriver::createPdo`)

- Always build a **full connect descriptor**, never the EZConnect `//host:port/svc`
  form, so timeouts can be set:

  ```
  (DESCRIPTION=(CONNECT_TIMEOUT=<s>)(TRANSPORT_CONNECT_TIMEOUT=<s>)(RETRY_COUNT=0)
    (ADDRESS=(PROTOCOL=TCP)(HOST=<host>)(PORT=<port>))
    (CONNECT_DATA=(SERVICE_NAME=<svc>)|(SID=<sid>)))
  ```

  DSN `oci:dbname=<descriptor>;charset=AL32UTF8`.
- **Injection guard:** host must be the address the connection policy resolved (as
  for the other drivers), and service name / SID must match
  `^[A-Za-z][A-Za-z0-9_$#.\-]{0,127}$`; anything with `(`, `)`, `=`, whitespace or
  quotes is refused in the request validator **and** again in the descriptor builder
  (`OracleConnectDescriptor`, unit-tested with hostile values).
- The PHP side also does the bounded TCP probe before `new PDO` (as the PostgreSQL
  driver does), because the client's own timeouts are not testable here.
- Through an SSH tunnel the descriptor uses the tunnel's local endpoint, like every
  other engine (`TunnelEndpoint`).
- After connect, one round trip sets the session up:
  `ALTER SESSION SET NLS_DATE_FORMAT='YYYY-MM-DD HH24:MI:SS'
  NLS_TIMESTAMP_FORMAT='YYYY-MM-DD HH24:MI:SS.FF6'
  NLS_TIMESTAMP_TZ_FORMAT='YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM'
  NLS_NUMERIC_CHARACTERS='.,'` and reads the version
  (`SELECT version_full FROM product_component_version` falling back to `version`).
  Below 12.2 → connection refused: "Oracle 12.2 or later is required."
- Error classification by ORA code: ORA-01017 → authentication failed; ORA-12514 /
  ORA-12505 → service/SID not found; ORA-12541 / ORA-12170 / ORA-12543 → unreachable
  / timeout; ORA-28000 → account locked; ORA-28001 → password expired. Messages are
  ours, never the raw client text.

### 3. Explorer (metadata)

All from `ALL_*` dictionary views, bound parameters, exact-case identifiers:

- **Databases:** one node, the service (`SYS_CONTEXT('USERENV','SERVICE_NAME')`);
  `selectsDatabaseOnConnect()` stays false.
- **Schemas:** `ALL_USERS`; `ORACLE_MAINTAINED = 'Y'` marked system (like
  PostgreSQL's system schemas). Default schema = `SYS_CONTEXT('USERENV',
  'CURRENT_SCHEMA')`.
- **Tables:** `ALL_TABLES` minus materialized-view containers, IOT overflow,
  `SECONDARY = 'Y'`, and recycle-bin objects (`DROPPED = 'YES'`). Row estimate =
  `NUM_ROWS` (null when never analysed).
- **Views / materialized views:** `ALL_VIEWS`, `ALL_MVIEWS`.
- **Procedures / functions:** `ALL_OBJECTS` with `OBJECT_TYPE IN ('PROCEDURE',
  'FUNCTION')` (standalone only; package members are not listed). Invalid objects are
  shown as such (`STATUS = 'INVALID'`).
- **Triggers:** `ALL_TRIGGERS` (table triggers in the table's node, as other engines).
- **Columns:** `ALL_TAB_COLUMNS` (+ `ALL_TAB_IDENTITY_COLS`, `ALL_COL_COMMENTS`);
  hidden/virtual columns (`ALL_TAB_COLS.HIDDEN_COLUMN`, `VIRTUAL_COLUMN`) flagged the
  way 8B flags CockroachDB's hidden `rowid`.
- **Indexes:** `ALL_INDEXES` + `ALL_IND_COLUMNS` (+ `ALL_IND_EXPRESSIONS` for
  function-based ones, shown as expressions).
- **Foreign keys:** `ALL_CONSTRAINTS` type `R` joined to the referenced constraint and
  `ALL_CONS_COLUMNS`.
- **Definitions (read-only):** `DBMS_METADATA.GET_DDL` for views, materialized views,
  procedures, functions and triggers, read as a CLOB, capped like other definitions.
  If the login lacks the privilege for another schema's object, fall back to
  `ALL_SOURCE` / `ALL_VIEWS.TEXT` and say so.
- **Search:** the existing object search, over `ALL_OBJECTS`.

### 4. SQL editor

- New `SqlDialect` case for Oracle in `SqlSplitter`:
  - `;` ends a SQL statement and is **removed** before execution (Oracle rejects it:
    ORA-00933/00911);
  - a PL/SQL unit (`BEGIN`, `DECLARE`, `CREATE [OR REPLACE] {PROCEDURE | FUNCTION |
    PACKAGE [BODY] | TRIGGER | TYPE [BODY]}`) runs until a line holding only `/`, or
    the end of the input, and **keeps** its final `;`;
  - `q'[...]'` quoting, `--` and `/* */` comments, `"quoted"` identifiers.
- Paging of the editor's results uses the existing bounded cursor (fetch up to
  `maxRows`), no query rewriting.
- **Changes need COMMIT (the user's choice, Oracle's own model).** The run's
  connection has autocommit off. DML stays pending until a `COMMIT` in the same run;
  `ROLLBACK`, `SAVEPOINT x` and `ROLLBACK TO x` typed by the user work as in Oracle.
  Each run is still self-contained (Phase 4 architecture A): at its end the driver
  checks `DBMS_TRANSACTION.LOCAL_TRANSACTION_ID`; if a transaction is still open it
  is rolled back and reported through the existing `transactionRolledBack` result
  with Oracle wording: "Changes not committed in this run were rolled back: add
  COMMIT to keep them." The same applies when a run fails or is cancelled midway.
- DDL commits on its own, and with it any DML still pending earlier in the run. A run
  that contained DDL after pending DML gets a note in the results: "Oracle committed
  the earlier changes when it ran the DDL statement."
- The data grid's edits are unchanged: they use the record editor's own transaction
  and COMMIT after the reviewed SQL.
- This differs from the other engines (each statement autocommits there unless the
  user opens a transaction); the difference is shown in the docs and as a one-line
  hint in the SQL editor's status bar for Oracle connections ("Oracle: changes need
  COMMIT").
- Statement timeout: PDO_OCI has no portable call timeout. If the PHP build defines
  `PDO::OCI_ATTR_CALL_TIMEOUT`, set it (milliseconds) from the query timeout; if not,
  the request timeout is the backstop and the limit is documented. The builder checks
  the PHP 8.2/8.3 sources for that attribute and records what is true.
- A PL/SQL unit that compiles with errors (Oracle: success with info, ORA-24344, and
  an INVALID object) is reported as **failed**, with its errors read from
  `ALL_ERRORS` (line, position, text) — never as success. (Builder-check answer, my
  call.)
- Cancel (`QueryCancellation`): from a second connection,
  `ALTER SYSTEM CANCEL SQL '<sid>, <serial#>'` (Oracle 18c+, needs the ALTER SYSTEM
  privilege). The session id comes from `SYS_CONTEXT('USERENV','SID')` and
  `V$SESSION` at start (if `V$SESSION` is not readable, cancel is reported as not
  available for this login, not faked). On 12.2 cancel is not offered.

### 5. Read-only mode

Oracle has no read-only session: `SET TRANSACTION READ ONLY` blocks DML, but DDL and
PL/SQL that run DDL commit first and then succeed. So, in read-only mode:

1. Each statement runs in its own read-only transaction, like the other drivers'
   per-statement wrapper: `SET TRANSACTION READ ONLY`, the statement, `ROLLBACK`
   (blocks INSERT/UPDATE/DELETE/MERGE/SELECT FOR UPDATE). The data grid's browse and
   count queries for read-only users go through the same wrapper. The run service is
   not changed. (Builder-check answer, my call.)
2. Each statement's leading keywords (after comments, via the splitter's
   `leadingWords`) must be `SELECT` or `WITH`; anything else (DDL, `BEGIN`/`DECLARE`
   blocks, `CALL`, `EXECUTE`, `ALTER SESSION`, `LOCK`, `GRANT`, `COMMIT`…) is refused
   with "Read-only mode runs SELECT statements only on Oracle."
3. The driver does **not** advertise `DriverFeature::ReadOnlySessions` (the
   database does not enforce a read-only session; the flag is informational today).
4. Documented limit: a function that uses `PRAGMA AUTONOMOUS_TRANSACTION` can still
   change data from inside a SELECT; read-only app users must be given a read-only
   Oracle login (CLAUDE.md §13 rule 9). The keyword check is a guard on top of the
   database's own permissions, not the permission system.

### 6. Data grid and editing

- Paging: `OFFSET :o ROWS FETCH NEXT :n ROWS ONLY` with a stable `ORDER BY`
  (requested sort, then the row key; without a key, `ROWID` for the page order only).
- Filters, search and count reuse the PostgreSQL-style operator mapping with Oracle
  syntax (`LIKE … ESCAPE '\'`, `UPPER()` for case-insensitive search; no `ILIKE`).
- **Row key:** the Phase 5 rule stands — primary key, else a NOT NULL unique key.
  ROWID is **not** used as an edit key (it can change with row movement, and IOTs use
  UROWID); tables without a key are read-only with the existing reason text.
- **Types** (PDO_OCI returns strings):
  - `NUMBER`, `FLOAT`, `BINARY_FLOAT/DOUBLE`: kept as text, exact (the 8B safe-integer
    rule already keeps big values as strings).
  - `DATE`, `TIMESTAMP[ WITH [LOCAL] TIME ZONE]`: ISO text via the NLS settings above;
    written back with `TO_DATE` / `TO_TIMESTAMP[_TZ]` and the same masks.
  - `CHAR`, `VARCHAR2`, `NCHAR`, `NVARCHAR2`, `CLOB`, `NCLOB`: text; LOB streams read up
    to the grid's existing large-value cap, the rest marked truncated (read-only beyond
    the cap, as other engines' large values).
  - `RAW`, `BLOB`: binary (existing binary display); `LONG`, `LONG RAW`, `BFILE`,
    `XMLTYPE`, `SDO_GEOMETRY`, object/collection types, `ROWID`/`UROWID`, `INTERVAL`:
    shown as text where Oracle can convert them, **read-only** with a reason.
- **Empty string = NULL:** `valueProblem()` for Oracle returns "Oracle stores an empty
  string as NULL." when an edit sets a non-null column to `''`, and the preview shows
  NULL for `''` on nullable columns.
- Identity columns (`GENERATED ALWAYS`) are read-only on insert/update;
  `GENERATED BY DEFAULT` may be left empty to take the default.
- Writes go through the existing record-editor transaction (single transaction, SQL
  preview first); `countRowsWithKey` guards that each change touches exactly one row.

### 7. Driver structure

```
app/Drivers/Oracle/
  OracleDriver.php            extends AbstractPdoDriver; capabilities without
                              SchemaEditing / ObjectEditing / DataExport / DataImport
  OracleConnectDescriptor.php descriptor builder + validation (pure, unit-tested)
  OracleErrorClassifier.php   ORA codes → our exceptions/messages (pure)
  OracleMetadata.php          dictionary queries (trait or helper)
  OracleValues.php            type mapping, literals, read-only reasons (pure)
app/Support/Sql/SqlDialect.php  + Oracle
```

`AbstractPdoDriver` implements the editor/export/import interfaces; the Oracle driver
must make their methods refuse cleanly (`DriverFeatureUnavailable`-style exception)
rather than generate SQL, in case any path skips the capability check. Registered in
`DatabaseDriverServiceProvider` like the others.

## Testing

Without a server, the following are proven by tests that run here:

- **Unit:** connect descriptor (normal values, IPv6, tunnel endpoint, every hostile
  value refused), error classification for each ORA code, splitter (statements,
  PL/SQL units, `/` lines, `q'[…]'`, comments), read-only keyword guard, paging and
  filter SQL text, value conversion and literals, empty-string rule, version gate.
- **Feature:** catalogue (`requiredExtension: pdo_oci`, `verified: false`, ssl modes),
  profile validation for service/SID, refusal of designer/object/export/import for an
  Oracle profile (with a test-double driver), dialog spec for the "untested" note.
- **Integration (ready, skipped here):** `tests/Integration/Drivers/OracleDriverTest`
  using the shared contract traits that apply to the core features (connection,
  authentication failure, metadata, table inspection, query execution, pagination,
  error handling, record editing), skipped with a clear message unless
  `DB_IT_ORACLE_HOST/PORT/SERVICE/USERNAME/PASSWORD` are set; it creates only
  `DBSTUDIO_IT_*` tables in the given schema and drops them afterwards. `.env.example`
  documents the variables. Its skip path runs in the normal suite.
- The usual gates: Pint, Larastan level 8 (without `pdo_oci`), vue-tsc, Vitest, build,
  Unit+Feature, the existing Integration suite unchanged.

## Known limits to document (docs/phase-8c-oracle.md)

- Untested against a real Oracle server; how to run the ready integration tests.
- Needs Oracle Instant Client; `pdo_oci` is PECL from PHP 8.4.
- No TLS (use the SSH tunnel); no designer/object editor/export/import yet.
- Read-only mode limits (§5); statement timeout depends on the PHP build (§4); cancel
  needs 18c + ALTER SYSTEM + V$SESSION access.
- Changes in the SQL editor need COMMIT in the same run; DDL commits on its own;
  empty string = NULL; unsupported types are read-only.

## Left to the builder

- Exact dictionary SQL and how it is split between files.
- Which shared integration traits apply unchanged and which need Oracle overrides.
- The precise wording of UI notes, keeping "untested on a real server".
- Whether `PDO::OCI_ATTR_CALL_TIMEOUT` exists in PHP 8.2/8.3 (record the finding).
