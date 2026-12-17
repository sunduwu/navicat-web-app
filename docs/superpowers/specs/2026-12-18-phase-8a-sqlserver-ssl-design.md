# Phase 8A — SQL Server driver and SSL certificates (design)

Date: 2026-12-18. Status: draft for approval. Branch: `phase8a-sqlserver-ssl`
(from `main` at 9fd951f, after the Phase 7B merge).

## Intent

Phase 8 of the CLAUDE.md roadmap (§20) adds SQL Server, Oracle and CockroachDB, SSH
tunnelling and SSL configuration. 8A delivers the parts this machine can verify now:
a Microsoft SQL Server driver that does everything the PostgreSQL driver does, and
certificate-based TLS for the engines that already exist. A user who manages SQL Server
databases next to MySQL and PostgreSQL gets the same explorer, editor, data grid,
designer, object editors, export and import; a user whose servers demand verified TLS can
connect without turning verification off.

## Decisions made with the user

1. **Phase 8 is split (choice "A").** 8A: SQL Server and SSL certificates. 8B: CockroachDB
   and SSH tunnels. 8C: Oracle, once an Oracle XE server and the Instant Client exist here.
2. **The driver uses Microsoft's `pdo_sqlsrv`** (5.12.0, the last release for PHP 8.2).
   The user allowed the download; the signed `php_pdo_sqlsrv_82_ts_x64.dll` is in
   `C:\xampp8\php\ext` and loads with `-d extension=pdo_sqlsrv_82_ts_x64`. `php.ini` is
   not changed.
3. Proposed in the same message, with no objection:
   - SQL Server gets the same reach as PostgreSQL: explorer, query tab, data tab, table
     designer, views, procedures, functions, triggers, table maintenance, export, import.
   - SQL logins only: no Windows authentication (the web server is not the user).
   - Uploaded certificates are encrypted in the application database, never shown again,
     and written to a private temporary file only while a connection opens.

Points marked *(my call)* were not discussed. The user can override any of them.

## Approaches

| | How | Trade-off |
|---|---|---|
| **A. `pdo_sqlsrv` (picked)** | Microsoft's PDO driver over ODBC Driver 17/18. | Real types, error numbers, multiple result sets; one extension to install (pecl on Linux). |
| B. `pdo_odbc` | The bundled ODBC bridge with ODBC Driver 17. | No download; every value is text, errors are generic, no query timeout per statement. |
| C. `pdo_dblib` (FreeTDS) | The Sybase-era protocol library. | Linux only; cannot be tested on this machine. |

## Goals

- A `SQLServer\SqlServerDriver` that implements every interface the PostgreSQL driver
  implements: lifecycle, introspection, query execution, `RecordEditorInterface`,
  `SchemaEditorInterface`, `ObjectEditorInterface`, `RowExportInterface`,
  `RowImportInterface`, and query cancellation.
- SQL Server 2016 SP1 and later (`CREATE OR ALTER`, `STRING_AGG` is 2017: avoid it or
  guard it). Tested on SQL Server 2022 Express, the server installed here.
- TLS with uploaded certificates: a CA certificate on MySQL, MariaDB and PostgreSQL,
  a client certificate and key on the same, and the modes `require`, `verify_ca`,
  `verify_full` wherever the engine can honour them.
- The connection dialog says plainly which modes and files each engine accepts.
- Every feature is tested against a real server before it is offered.

## Non-goals (8A)

- CockroachDB, SSH tunnels (8B); Oracle (8C).
- Windows / Kerberos / Azure AD authentication, Always Encrypted, Always On routing.
- Uploading a CA for SQL Server: ODBC Driver 17 verifies against the Windows (or OpenSSL)
  trust store only. A CA file needs ODBC Driver 18 (`ServerCertificate`); listed as a
  known limit.
- Linked servers, synonyms, CLR objects, partition schemes, full-text catalogues, XML and
  spatial *editing* (they are shown read-only).
- Backup and restore (Phase 9).

## Anti-goals: failures even if it "works"

- A user without *Modify records* or *Modify schemas* runs SQL that changes data because
  SQL Server has no read-only transaction.
- A value is changed without the user being told: `datetime` rounding to 1/300 s,
  `money` to four places, `nvarchar` truncation, `float` → `real`.
- A certificate, key or password appears in an API response, a log line, the jobs table,
  an exception message or the audit log.
- A certificate file is left on disk after the connection opened, or is readable by
  another account.
- A mode that does not verify is labelled as if it did.
- One user's import or export reads another server than the one it was started on.

## Constraints

- All the rules of CLAUDE.md §13 and §21. Credentials and certificates are encrypted with
  the existing `CredentialEncryptionService` key.
- Tests may create and drop only `dbstudio_it_*` databases; they may not create logins.
  The SQL Server test login is created by the user (see *Test setup*).
- No new Composer or npm dependency *(my call: nothing in this phase needs one)*.
- MySQL 8 stays unverified.

## Design

### 1. Connection

- DSN: `sqlsrv:Server=tcp:{host},{port};Database={db};LoginTimeout={timeout};APP=DB Studio`
  plus the TLS keywords below. The `MultipleActiveResultSets` flag stays off.
- Attributes: `ERRMODE_EXCEPTION`, `SQLSRV_ATTR_ENCODING = UTF8`,
  `SQLSRV_ATTR_FETCHES_NUMERIC_TYPE = false` (numbers come back as text and are typed by
  the driver, as decimals already are elsewhere), `SQLSRV_ATTR_QUERY_TIMEOUT` per statement.
- The session runs with `SET ANSI_NULLS, QUOTED_IDENTIFIER, ANSI_PADDING, ANSI_WARNINGS,
  CONCAT_NULL_YIELDS_NULL, ARITHABORT ON; SET XACT_ABORT OFF; SET LOCK_TIMEOUT {ms}`.
- Port: default 1433. Named instances need a fixed TCP port (the SQL Browser is not used)
  *(my call)*.
- The connection can read every database the login may open: the explorer uses
  three-part names (`[db].sys.tables`), like MySQL. `databaseBoundConnections()` stays
  false.
- Errors map to the existing exception types by error number: 18456 → authentication
  failed; 4060 → database unavailable; 1205 deadlock; 1222 lock timeout; 3621/2627/2601/
  515/547/8152/2628/245/8114/220 → statement errors with the server's message. Messages
  are cleaned of the `[Microsoft][ODBC Driver 17 for SQL Server][SQL Server]` prefix.
- Cancellation: `@@SPID` is the session id; cancelling runs `KILL {spid}` on a second
  connection. The feature is reported only when the login has `ALTER ANY CONNECTION`
  (checked once after connecting) *(my call)*.
- Server version from `SERVERPROPERTY('ProductVersion')`; versions before 13.0.4001
  (2016 SP1) are refused with a clear message.

### 2. Read-only execution

SQL Server has no read-only transaction or session. Following the existing contract
(`QueryOptions::readOnly` is enforced by the engine or refused):

- **User SQL with `readOnly = true` is refused** with: "SQL Server cannot run a statement
  in read-only mode. Running SQL here needs the Modify records or Modify schemas
  permission." This affects the query tab, routine execution and the query export of 7A
  for such users.
- **Query exports (7A "Full Result…") are refused for everyone on SQL Server**, because
  7A always runs them read-only. Table, selected-row and multi-table exports work: their
  SQL is generated by the driver.
- Statements the driver builds itself (table pages, counts, export reads) are plain
  `SELECT`s and run without the flag.

### 3. Query execution

- **Batches, not statements.** T-SQL does not require semicolons, so splitting on them is
  wrong. A script is split only on `GO` lines (optionally `GO n`), the client-side batch
  separator of SSMS and sqlcmd; each batch is sent whole and every result set is read
  with `nextRowset()`. The query tab shows one result per result set, as MySQL `CALL`
  results are shown today. "Execute selected" sends the selection as one batch.
  `SqlSplitter` gets a T-SQL mode for `GO` that respects strings, `[identifiers]` and
  comments.
- Row counts of statements without results (`INSERT`, `UPDATE`) are reported per result.
- `PRINT` and `RAISERROR` with severity ≤ 10 are shown as messages where `pdo_sqlsrv`
  exposes them (`errorInfo` warnings); otherwise they are a known limit.
- `maxRows` stops fetching at `maxRows + 1`; the rest of the result is discarded by
  closing the cursor (forward-only, the default).
- Transactions are per run, as in Phase 4: an open transaction left by the script is
  rolled back (`@@TRANCOUNT > 0`).
- The 4 editor features: T-SQL keywords and functions for autocomplete; the formatter
  already maps `sqlsrv` to `transactsql`; `[bracket]` quoting already exists.
- EXPLAIN: `SET SHOWPLAN_XML ON` is offered only if it works with `pdo_sqlsrv`; otherwise
  Explain is unavailable for SQL Server *(my call)*.

### 4. Introspection (explorer and structure tab)

- Databases: `sys.databases` where `HAS_DBACCESS(name) = 1`; `master`, `model`, `msdb`,
  `tempdb` marked as system.
- Schemas: `sys.schemas`, system schemas (`sys`, `INFORMATION_SCHEMA`, `guest`, `db_*`)
  marked as system. Default schema: `SCHEMA_NAME()`.
- Tables and views: `sys.tables`, `sys.views` (row estimate from `sys.partitions`).
- Columns: `sys.columns` + `sys.types`, with identity (seed, increment), computed
  definition, default constraint name and definition, collation, nullability, comments
  from `MS_Description` extended properties.
- Indexes: `sys.indexes` + `sys.index_columns` (clustered, unique, primary key, included
  columns, filter). Foreign keys: `sys.foreign_keys` with actions.
- Procedures, functions (scalar, inline and multi-statement table-valued), triggers
  (table DML triggers; database DDL triggers are listed read-only), from `sys.objects`
  and `sys.sql_modules`. Encrypted modules show "The definition is encrypted."
- Object search uses the same catalogues.

### 5. Data tab and values

- Paging: `ORDER BY {key or (SELECT NULL)} OFFSET n ROWS FETCH NEXT m ROWS ONLY`.
- Value conversion (`PdoValueConverter` per engine):

  | SQL Server type | Shown as | Written from |
  |---|---|---|
  | `bit` | boolean | true/false, 1/0 |
  | `tinyint`…`bigint`, `decimal`, `numeric`, `money`, `smallmoney` | exact text | text, no rounding; `money` beyond 4 places is refused |
  | `float`, `real` | text | text |
  | `date`, `time(n)`, `datetime2(n)`, `datetimeoffset(n)` | ISO text | ISO text |
  | `datetime`, `smalldatetime` | ISO text | ISO text; a value the type would round is refused |
  | `char`/`varchar`/`nchar`/`nvarchar`/`text`/`ntext` | text | text (always sent as `nvarchar`) |
  | `binary`/`varbinary`/`image`/`rowversion` | binary | binary; `rowversion` read-only |
  | `uniqueidentifier` | text | text |
  | `xml` | text (read-only in the grid) | — |
  | `geography`, `geometry`, `hierarchyid`, `sql_variant` | text via `.ToString()`/`CAST` (read-only) | — |

- Editing needs a primary key or a unique index on NOT NULL columns, as elsewhere. Writes
  use the key in `WHERE`; `rowversion`, computed and identity columns are not writable.

### 6. Table designer and object management

- DDL generated for SQL Server: `CREATE TABLE`, `ALTER TABLE ADD / ALTER COLUMN /
  DROP COLUMN`, named `DEFAULT` constraints (dropped by name before a type or default
  change), `sp_rename` for tables, columns and indexes, `CREATE [UNIQUE] [CLUSTERED |
  NONCLUSTERED] INDEX`, `ALTER TABLE … ADD CONSTRAINT … FOREIGN KEY`. DDL is transactional:
  the whole plan runs in one transaction.
- The preview warns about destructive changes as for the other engines, and also when a
  column change rebuilds data (type changes) and when an identity property would have to
  change (not possible in place: refused with a message).
- Views, procedures, functions, triggers: the SQL-first editor of 6B with `CREATE OR
  ALTER`. Triggers: `ENABLE/DISABLE TRIGGER`. Running a procedure or function as in 6B,
  with parameters from `sys.parameters`.
- Maintenance: *Analyze* → `UPDATE STATISTICS`; *Optimize* → `ALTER INDEX ALL ON … REBUILD`
  (offered with a warning that it locks the table on Express/Standard). Truncate as
  elsewhere.

### 7. Export and import

- Export: streaming forward-only reads. A consistent snapshot uses `SNAPSHOT` isolation
  when the database allows it (`snapshot_isolation_state = 1`); otherwise the export reads
  `READ COMMITTED` and says so in a warning *(my call)*.
- SQL files: `CREATE TABLE` built from the catalogue (columns, identity, defaults,
  keys, indexes, foreign keys after the rows), `INSERT` batches of at most 1,000 rows
  (the T-SQL limit) with `SET IDENTITY_INSERT ON/OFF`, `GO` between batches.
- Import: one transaction; batches limited to 1,000 rows and 2,000 parameters.
  Duplicates: *report* via insert; *keep* via `INSERT … WHERE NOT EXISTS`; *update* via
  `UPDATE` then `INSERT` for rows not found, inside the batch's savepoint. An identity
  column that is mapped turns `IDENTITY_INSERT` on for the import.
- **Doomed transactions.** Some errors make SQL Server abort the whole transaction
  (`XACT_STATE() = -1`). After any rejected batch the driver checks `XACT_STATE()`; if the
  transaction is doomed the import fails (nothing kept) instead of treating the row as
  bad. The value converter prevents the common conversion errors before they reach the
  server.
- SQL files run with the batch rules of §3, stopping at the first failing batch.

### 8. SSL certificates (all engines)

- **Storage.** Three new encrypted columns on `connection_profiles`: `ssl_ca`,
  `ssl_cert`, `ssl_key` (PEM text, each at most 64 KB), plus non-secret metadata for the
  dialog: subject, issuer, expiry and SHA-256 fingerprint of each certificate. The key
  never has metadata beyond "a key is stored". An encrypted key with a passphrase is
  refused *(my call: PDO cannot pass a key passphrase for MySQL)*.
- **API.** The connection settings accept `sslCa`, `sslCert`, `sslKey` as PEM strings,
  with the same keep / replace / remove rules as the password: omitted keeps the stored
  value, `null` removes it. The browser reads the chosen file and sends its text. Each is
  parsed with OpenSSL before it is stored (a certificate must parse as X.509, a key must
  match the certificate). Responses carry only the metadata and `hasSslKey`.
- **Use.** At connect, the needed values are written to files in
  `storage/app/private/tls/` with random names (mode 0600 on Linux; on Windows the
  folder's own permissions, outside the web root), passed to
  the driver, and deleted right after the connection opens or fails (in `finally`). The
  directory is cleaned of files older than a minute by the existing hourly scheduler
  *(my call)*. Duplicating a profile copies the certificates; deleting it removes them.
- **Modes per engine** (only those that pass an integration test are offered):

  | Engine | Modes | Notes |
  |---|---|---|
  | PostgreSQL | disable, prefer, require, verify_ca, verify_full | `sslrootcert`, `sslcert`, `sslkey` |
  | MySQL, MariaDB | disable, prefer, require, verify_ca, verify_full | `PDO::MYSQL_ATTR_SSL_CA/CERT/KEY`, `SSL_VERIFY_SERVER_CERT`; verify_full only if hostname checking is proven |
  | SQL Server | disable, require, verify_full | disable = `Encrypt=no` (only the login is encrypted); require = `Encrypt=yes; TrustServerCertificate=yes`; verify_full = `Encrypt=yes; TrustServerCertificate=no` against the system trust store; no file upload. New SQL Server profiles default to require, since every SQL Server has a certificate *(my call)*; a stored "prefer" is read as require. |
  | SQLite | disable | — |

  `verify_ca` and `verify_full` require a CA file (except on SQL Server). The current
  "prefer" stays the default.
- **Audit.** `connection.update` records which certificate fields changed, never their
  content.
- **Dialog.** An SSL section: mode, then file choosers for CA, client certificate and key
  with "stored: subject, expires …" and Remove; text explaining what each mode checks.
  The "arrive in Phase 8" notes go, except for SSH (8B).

### 9. Engine catalogue and UI

- `EngineCatalog` marks SQL Server available when `pdo_sqlsrv` is loaded, and shows how
  to load it otherwise (as for `pdo_pgsql`).
- Explorer: databases → schemas → object groups, as for PostgreSQL.
- Everything else reuses the existing components; engine differences come from the
  driver's capabilities.

## Test setup (done by the user, with exact steps from the builder)

1. SQL Server: mixed authentication on; TCP/IP on with port 1433; restart the service.
2. A login (e.g. `dbstudio_it`) with `dbcreator` and `ALTER ANY CONNECTION`; its details
   in `.env.testing` as `DB_IT_SQLSRV_HOST/PORT/USERNAME/PASSWORD`. Tests create and drop
   only `dbstudio_it_*` databases.
3. TLS for the verify modes: a test CA and server certificates generated into a folder
   outside the repository by a script the builder writes; the user installs them on
   PostgreSQL (`ssl = on`, `ssl_cert_file`, `ssl_key_file`) and MariaDB 3307 (`ssl-ca`,
   `ssl-cert`, `ssl-key`) and restarts those services. Tests that need TLS are skipped,
   with a message, until `DB_IT_TLS_CA` points at the CA.
4. `-d extension=pdo_sqlsrv_82_ts_x64` added to the documented test, worker and dev
   server commands.

## Testing

- Driver contract tests for SQL Server: connection, authentication failure, timeout,
  metadata, table inspection, query execution with several result sets and `GO`,
  pagination, errors, cancellation, record editing, schema plans, object editing,
  export streams, import batches (including doomed transactions), value round trips for
  every type in §5.
- Integration round trips: export → import in every format, SQL file restore into a
  second database.
- TLS: each offered mode on each engine succeeds against a server with the test CA and
  fails against one whose certificate does not match; no certificate file remains
  afterwards.
- Feature tests: certificate validation, keep/replace/remove, no certificate content in
  any response or log, audit entries.
- Frontend: SSL section of the dialog, engine availability, SQL Server in the explorer.
- Browser check on the dev server with SQL Server and a TLS connection.

## Known limits to document

- SQL Server: no read-only execution, so query exports are not offered and users without
  modify permissions cannot run SQL there; CA upload needs ODBC Driver 18; Windows
  authentication is not supported; `PRINT` messages depend on what `pdo_sqlsrv` exposes;
  SQL Server 2016 SP1 or later.
- MySQL 8 unverified.

## Left to the builder

Class names not given above, the split of the driver into traits or helper classes (as
for MySQL and PostgreSQL), exact wording, the T-SQL keyword list, and the order of tasks.
