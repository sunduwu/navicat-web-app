# Database drivers

Every engine (MySQL, MariaDB, PostgreSQL, SQL Server, SQLite, Oracle, CockroachDB…) is
one class in its own folder here, implementing
`App\Contracts\Database\DatabaseDriverInterface`. Adding an engine never requires
changes to controllers, services or the UI.

| Engine       | Directory      | Planned phase |
|--------------|----------------|---------------|
| MySQL        | `MySQL/`       | 2             |
| MariaDB      | `MariaDB/`     | 2             |
| PostgreSQL   | `PostgreSQL/`  | 2             |
| SQLite       | `SQLite/`      | 2             |
| SQL Server   | `SQLServer/`   | 8             |
| Oracle       | `Oracle/`      | 8C (core)     |
| CockroachDB  | `CockroachDB/` | 8             |

## How the pieces fit

```
Controller / Service
      │  ConnectionConfig (decrypted profile; secrets redacted, not serializable)
      ▼
DatabaseConnectionManager ── ConnectionPolicy (SSRF + SQLite path rules)
      │                    ── DriverRegistry (engine → driver class)
      │                    ── events: ConnectionOpened / Closed / Failed / Tested
      ▼
DatabaseDriverInterface  =  ConnectionLifecycleInterface
                          + SchemaIntrospectorInterface
                          + QueryExecutorInterface
                          + type() + capabilities()
```

- Code never instantiates a driver directly. It asks the manager:
  `$manager->connection($config, $database)` for a live connection, or
  `$manager->test($config)` for the "Test connection" button.
- The manager reuses connections within one request or job, keyed by connection id
  **and** database, pings idle ones, reconnects dead ones and closes everything at the
  end of the request or job.
- Services type-hint the narrowest contract they need, for example
  `SchemaIntrospectorInterface` for the explorer.

## Adding an engine: checklist

1. Create `app/Drivers/<Engine>/<Engine>Driver.php` implementing `DatabaseDriverInterface`.
2. Register it in `config/database-drivers.php`.
3. Make sure `DatabaseType` has the engine, with its port, PHP extension and object types.
4. Add integration tests against a Docker database (CLAUDE.md §18): connect, auth failure,
   metadata, query execution, pagination and error handling.

The engine shows as **Ready** in the UI once the driver is registered and its PHP
extension is loaded.

## Rules every driver must follow

**Connections**
- Connect to `$config->connectHost()`, which is the address `ConnectionPolicy` validated,
  and use `$config->effectivePort()`.
- Honour `connectTimeoutSeconds`. Apply `SslConfig`, or throw
  `UnsupportedFeatureException` if the requested SSL mode can't be honoured.
- Never put user values into a DSN without validating or escaping them. Reject values
  containing DSN separators the engine can't escape (for example `;` in PDO DSNs).
- Accept only a documented allow-list of `$config->options`.
- Never return or expose the native handle (PDO, resource), and never use persistent
  connections.

**Errors**
- Throw only `DatabaseDriverException` subclasses: `AuthenticationFailedException`,
  `ConnectionTimeoutException`, `ConnectionFailedException`, `QueryExecutionException`
  (with SQLSTATE, engine code and position), `UnsupportedFeatureException` or
  `NotConnectedException`.
- Pass engine messages through `ErrorMessageSanitizer` before throwing.
- `disconnect()` and `ping()` never throw.

**Metadata**
- Use the engine's own catalogue (`information_schema`, `pg_catalog`, `sys.*`, `ALL_*`,
  `sqlite_master`) with bound parameters.
- Return the typed DTOs from `App\Data\Database\Metadata`, sorted by name (columns by
  position).
- Report native type names as-is; don't normalise types across engines.

**Queries**
- Execute ONE statement, binding parameters rather than interpolating them.
- Enforce the timeout with the engine's own mechanism.
- Stream rows and stop at `maxRows + 1` to set `truncated`. Never fetch everything.
- Enforce `readOnly` at engine level (read-only transaction or session, or
  `PRAGMA query_only`). Never inspect the SQL text to decide. If the engine can't
  enforce it, throw `UnsupportedFeatureException`.
- Return JSON-safe cells: big integers and decimals as strings, binary as `BinaryValue`.
- Quote every identifier with `quoteIdentifier()`, and validate sort columns against
  `getColumns()`.

**Capabilities**
- Report runtime features (`DriverFeature`) in `capabilities()`, after `connect()` when
  they depend on the server version.
- Optional abilities (cancellation, EXPLAIN, DDL generation, backup) come as separate
  interfaces the driver may also implement. Never add them to `DatabaseDriverInterface`.
- Imports (Phase 7B) use `RowImportInterface` with `DriverFeature::DataImport`: describe a
  table for an import (`importTable`, including whether it can roll back), suggest a column
  type for a detected field, then `beginImport` (one transaction), `insertRows` batches of
  bound values (a batch is all or nothing; a bad batch throws `RowRejectedException` and the
  import goes on row by row), `commitImport` or `rollBackImport`, and always `endImport`.
  MySQL and MariaDB run it in strict mode; PostgreSQL moves sequences past imported ids.
  `Pdo\PdoRowImport` holds what the engines share.

## Implemented drivers (Phases 2, 8A, 8B and 8C)
`MySQL\MySqlDriver`, `MariaDB\MariaDbDriver`, `PostgreSQL\PostgreSqlDriver`,
`SQLite\SqliteDriver`, `SQLServer\SqlServerDriver` (Phase 8A),
`CockroachDB\CockroachDbDriver` (Phase 8B) and `Oracle\OracleDriver` (Phase 8C, core
only, untested on a real server), all built on
`Pdo\AbstractPdoDriver`. Each one has a
real-server contract test in `tests/Integration/Drivers/` (extend
`DriverIntegrationTestCase`, or `NetworkDriverIntegrationTestCase` for server
engines). See `docs/phase-2-database-connectivity.md` for engine notes and limitations.

### SQL Server (Phase 8A)
`SqlServerDriver` uses `pdo_sqlsrv` with MARS off. Its parts sit in traits:
`SqlServerSchemaEditing` (designer, with `SqlServerSchemaGenerator`),
`SqlServerObjectEditing` (with `SqlServerObjectPlanner`), `SqlServerRowExport`,
`SqlServerRowImport`. `SqlServerValues` checks values SQL Server would change without
an error. Differences the shared code allows for:
- `QueryOptions::readOnly` is refused (no read-only transaction), and
  `DatabaseType::runsReadOnlyQueries()` is false, so query exports are refused.
- A batch is split only on `GO`; every result set is returned (`QueryResult::moreResults`).
- Export reads use SNAPSHOT where the database allows it, else they warn
  (`RowExportInterface::exportWarnings()`); SQL files are GO batches (`SqlWriter::for()`).
- Imports use `SAVE TRANSACTION` (`PdoRowImport::importSavepoint()`), check
  `XACT_STATE()` after a rejected batch (`afterRejectedBatch()`), and look for values
  `TRY_CONVERT` refuses before inserting, because a failed conversion ends the whole
  transaction. See `docs/phase-8a-sqlserver-ssl.md` for the limits.

### CockroachDB (Phase 8B)
`CockroachDbDriver` extends `PostgreSqlDriver` and overrides through protected hooks
there (`checkServer`, `afterReadOnlyBegin`, `runsNonQueriesOutsideTransaction`,
`systemSchemas`, `schemaGenerator`, `objectDdlIsTransactional`,
`afterObjectTransactionBegin`, `snapshotBeginSql`, `primaryKeyInCreateTable`,
`exportsConstraint`). `CockroachDbSchemaGenerator` makes designer plans non-atomic
(type changes alone, `ALTER PRIMARY KEY`); `CockroachDbDataTransfer` holds the export and
import differences. Read-only work runs with `SET LOCAL autocommit_before_ddl = off`.
See `docs/phase-8b-cockroachdb-ssh.md` for the limits.

### Oracle (Phase 8C)
`OracleDriver` uses `pdo_oci` with autocommit off (Oracle's COMMIT model) and was built
without an Oracle server: `DatabaseType::verifiedOnRealServer()` is false for it, and
`tests/Integration/Drivers/OracleDriverTest` (standalone: the shared contract's fixed
`dbs_*` names, scratch databases and autocommit do not fit Oracle) is skipped until
`DB_IT_ORACLE_*` is set. The pure parts carry the unit tests: `OracleConnectDescriptor`
(validated connect descriptor), `OracleErrorClassifier` (ORA codes, no client text),
`OracleStatementKind` (read-only guard, DDL-commit note, created PL/SQL units),
`OracleValues` (NLS masks, writable types, empty string = NULL), `OracleSql` (paging,
case-insensitive LIKE, compared and selected columns, bounded LOB reads) and
`OracleMetadata` (`ALL_*` dictionary queries). `OracleClosedFeatures` refuses the
designer, object editor, export and import. Two hooks in `AbstractPdoDriver` exist for
it: `emptyCondition()` and `convertFetchedRow()`. See `docs/phase-8c-oracle.md`.

### SSH tunnels (Phase 8B)
`DatabaseConnectionManager` opens an `Ssh\SshTunnel` (OpenSSH `ssh -N -L`, shared per
profile while requests overlap) and hands the driver a `TunnelEndpoint` through
`ConnectionConfig`. Drivers connect to the local port; PostgreSQL and CockroachDB also
send the real host name for verify_full (`DatabaseType::verifiesNameThroughTunnel()`).

## Known limitations
- The manager does not check *who* may use a connection. Callers must authorize the
  saved profile with `ConnectionProfilePolicy` first. `ConnectionProfileService` and
  `DatabaseMetadataService` are the entry points that do this correctly.
