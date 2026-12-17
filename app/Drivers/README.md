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
| Oracle       | `Oracle/`      | 8             |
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

## Implemented drivers (Phase 2)
`MySQL\MySqlDriver`, `MariaDB\MariaDbDriver`, `PostgreSQL\PostgreSqlDriver` and
`SQLite\SqliteDriver`, all built on `Pdo\AbstractPdoDriver`. Each one has a
real-server contract test in `tests/Integration/Drivers/` (extend
`DriverIntegrationTestCase`, or `NetworkDriverIntegrationTestCase` for server
engines). See `docs/phase-2-database-connectivity.md` for engine notes and limitations.

## Known limitations
- SSH tunnels are rejected with "planned for Phase 8"; there is no tunnel provider yet.
- The manager does not check *who* may use a connection. Callers must authorize the
  saved profile with `ConnectionProfilePolicy` first. `ConnectionProfileService` and
  `DatabaseMetadataService` are the entry points that do this correctly.
