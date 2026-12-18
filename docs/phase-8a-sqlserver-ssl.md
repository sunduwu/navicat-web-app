# Phase 8A — SQL Server and SSL certificates

Phase 8A adds Microsoft SQL Server as a full engine (connections, SQL editor, explorer, data tab, table designer, views, routines and triggers, maintenance, export and import), and TLS certificates for every network engine: a CA, a client certificate and a key can be uploaded per connection, and the verify modes are offered where an integration test proves them. CockroachDB and SSH tunnels are Phase 8B, Oracle is 8C.

## Loading pdo_sqlsrv

SQL Server is reached through Microsoft's `pdo_sqlsrv` extension (Microsoft Drivers for PHP for SQL Server, 5.12 for PHP 8.2) and the Microsoft ODBC Driver 17 or 18 for SQL Server.

1. Install the ODBC driver (17 or 18) from Microsoft.
2. Copy `php_pdo_sqlsrv_82_ts_x64.dll` (the thread-safe x64 build for XAMPP's PHP 8.2) into `C:\xampp8\php\ext`.
3. Load it per process. `php.ini` is not changed:

```powershell
php -d extension=pdo_sqlsrv_82_ts_x64 -d extension=pdo_pgsql -d extension=zip artisan serve --port=8001
```

```powershell
php -d extension=pdo_sqlsrv_82_ts_x64 -d extension=pdo_pgsql -d extension=zip artisan queue:work exports --queue=exports --tries=1 --timeout=0
```

The web server and the worker both need the extension: exports and imports run in the worker. Without it, the connection dialog lists SQL Server as unavailable and names the missing extension.

## Preparing the server

- SQL Server 2016 SP1 (13.0.4001) or later; older versions are refused at connect with a message that names the version needed.
- Mixed (SQL Server and Windows) authentication, and TCP/IP on a fixed port (1433 by default). Named instances need a fixed TCP port: the SQL Browser service is not used.
- A SQL login. Cancelling a running query needs `ALTER ANY CONNECTION`. The app checks this once after connecting and offers **Stop** only when the login has it.

## TLS modes

| Engine | Modes offered | Files |
|---|---|---|
| PostgreSQL | disable, prefer, require, verify_ca, verify_full | CA, client certificate, key |
| MySQL, MariaDB | disable, prefer, require, verify_ca, verify_full | CA, client certificate, key |
| SQL Server | disable, require, verify_full | none: verify_full checks against the Windows trust store |
| SQLite | disable | — |

- **SQL Server.** disable sends `Encrypt=no`, so only the login is encrypted. require sends `Encrypt=yes; TrustServerCertificate=yes`. verify_full sends `Encrypt=yes; TrustServerCertificate=no`. New SQL Server connections start at require, since every SQL Server has a certificate. A stored prefer connects as require.
- **verify_ca and verify_full need a CA file** on PostgreSQL, MySQL and MariaDB.
- **Storage.** Uploaded PEM files (at most 64 KB each) are encrypted in `connection_profiles`, like the password. Each file is checked with OpenSSL first: a certificate must parse, a key must match the client certificate, and a key with a passphrase is refused.
- **What the dialog and API show.** Subject, issuer, expiry and SHA-256 fingerprint of each certificate, and only whether a key is stored. Omitting a file keeps it; `null` removes it.
- **At connect** the files are written to `storage/app/private/tls/` with random names and deleted as soon as the connection opens or fails. The hourly `exports:prune` also removes any file older than a minute.
- **Copies and audit.** Duplicating a connection copies its certificates. The audit log records which certificate fields changed, never their content.

## SQL Server in the app

- **SQL editor.**
  - **Batches.** Scripts are split only on `GO` lines (`GO n` runs a batch n times), as SSMS and sqlcmd do; semicolons never split. "Execute selected" sends the selection as one batch.
  - **Results.** Every result set of a batch is shown as its own result tab (`2`, `2.1`, …). `PRINT` and other informational messages appear in Messages.
  - **Editor.** T-SQL keywords in autocomplete, T-SQL formatting, and `[bracket]` names.
- **Read-only users.** SQL Server has no read-only transaction or session. A user without the Modify records or Modify schemas permission cannot run SQL on SQL Server and gets "SQL Server cannot run a statement in read-only mode. Running SQL here needs the Modify records or Modify schemas permission." The same goes for running routines. Table pages, counts and export reads are built by the driver and work for everyone who may read.
- **Explorer and structure tab.**
  - **Objects.** Databases, schemas, tables, views, procedures, functions (scalar, inline and multi-statement table-valued) and table triggers.
  - **Indexes.** Clustered, unique, filtered and included columns are shown. Encrypted modules show "-- The definition is encrypted."
- **Data tab.** Values are shown exactly:
  - **Numbers.** Integers as numbers; `bigint` beyond 2^53, `decimal`, `money`, `float` and `real` as the server's text.
  - **Other types.** `bit` as true/false; binary as bytes; `geography`, `geometry`, `hierarchyid` and `sql_variant` as text.
  - **Read-only columns.** Identity, `rowversion`, computed, `xml` and the spatial/`hierarchyid`/`sql_variant` columns show why.
  - **Values the server would change.** Text outside a `varchar` column's code page, `datetime` milliseconds that do not end in 0, 3 or 7, `smalldatetime` seconds, and `money` with more than four decimals are refused before anything runs, with the reason.
- **Table designer.**
  - **ALTER TABLE.** Changes become `ALTER TABLE` statements. Defaults are named constraints (`DF_<table>_<column>`). A column whose type, default or collation changes is rebuilt with its indexes, keys and default constraint.
  - **Renames and comments.** Renames use `sp_rename`. Comments are `MS_Description` extended properties.
  - **Refused.** Changing the identity of an existing column, and TRUNCATE … CASCADE.
- **Objects.**
  - **Saving.** Views, procedures, functions and triggers are edited as their `CREATE` statement. Saving an existing object runs it as `ALTER` (or as written, for `CREATE OR ALTER`), so permissions and dependants are kept. An unqualified name must belong to the login's default schema.
  - **Triggers.** They are enabled and disabled from the explorer. A disabled trigger stays disabled when its definition is saved.
  - **Running routines.** Procedures and functions run with bound arguments. OUTPUT parameters take a value and show the value after the call. Procedures show every result set.
  - **Maintenance.** Analyze runs `UPDATE STATISTICS`; Optimize runs `ALTER INDEX ALL … REBUILD`, with a warning that it locks the table.
- **Export.**
  - **Consistency.** Reads use a `SNAPSHOT` transaction when the database allows snapshot isolation. Otherwise each table is read committed, and the export finishes with a warning that says so.
  - **SQL files.** They are `GO` batches that SSMS, sqlcmd and this app's SQL import all read. `CREATE TABLE` comes from the catalogue (identity, defaults, checks, computed columns, collations, comments). Keys, indexes and foreign keys come after the rows. INSERTs hold 100 rows, between `SET IDENTITY_INSERT … ON/OFF`, and the identity is reseeded to where the source's was.
  - **Full query results ("Full Result…") are not offered**, because the export would run the user's statement without a read-only guarantee.
- **Import.**
  - **Batches and duplicates.** One transaction, with a savepoint per batch of at most 500 rows and 2,000 bound values. Duplicates are reported, kept (`INSERT … WHERE NOT EXISTS`) or updated (`UPDATE … FROM`, then the insert).
  - **Identity values.** Mapping the identity column writes its values with `IDENTITY_INSERT` on for the import.
  - **Conversion errors.** A text SQL Server cannot convert to a date, number or uniqueidentifier would end the whole transaction, not one statement. Each batch is therefore checked first with `TRY_CONVERT`, and such rows are bad rows.
  - **Lost transactions.** When an error still ends the transaction (a trigger's `THROW`), the import fails and keeps nothing.
  - **SQL files** run `GO` batch by batch and stop at the first failing batch.

## Integration tests

SQL Server tests read `DB_IT_SQLSRV_HOST/PORT/USERNAME/PASSWORD` from `.env.testing` (gitignored). The login needs `dbcreator`, plus `ALTER ANY CONNECTION` and `VIEW SERVER STATE` for the cancellation test. Tests create and drop only `dbstudio_it_*` databases.

```powershell
php -d extension=pdo_sqlsrv_82_ts_x64 -d extension=zip vendor/bin/phpunit --testsuite Integration --filter SqlServerDriverTest
```

TLS tests need throwaway servers with test certificates:

1. Make the certificates in a folder outside the repository. Never use them on a real server:

   ```powershell
   php scripts/tls/make-test-certificates.php C:\dbstudio-tls localhost
   ```

   The script writes `ca.pem`, `server.pem`/`server.key`, `client.pem`/`client.key` and `wrong-ca.pem`, and prints the server settings to add. It never prints a key.
2. Configure a PostgreSQL and a MariaDB with those settings (`ssl = on`, `ssl_cert_file`, `ssl_key_file`, `ssl_ca_file`; `ssl-ca`, `ssl-cert`, `ssl-key`).
3. Fill in `DB_IT_TLS_DIR` and the `DB_IT_TLS_*` lines of `.env.example` in `.env.testing`.

Until they are set, the TLS tests are skipped with a message.

## Known limits

- SQL Server has no read-only execution. Query exports are not offered, and users without a modify permission cannot run SQL or routines there.
- No CA, client certificate or key can be uploaded for SQL Server: ODBC Driver 17 takes no CA file (Driver 18 would be needed). verify_full checks the server against the Windows trust store.
- Windows (integrated) authentication is not supported; use a SQL login.
- Explain is not offered on SQL Server.
- Database-level DDL triggers are not listed in the explorer.
- Views, routines and triggers are not renamed on SQL Server: `sp_rename` would leave their stored definition with the old name. Save a copy under the new name and drop the old one.
- A comment above the `CREATE` of a view or routine is not kept when it is saved; comments inside the body are.
- Routines with table-valued parameters cannot be run from the run panel; call them from the SQL editor.
- A collation whose code page `iconv` does not know is not checked. SQL Server would store `?` for characters outside it.
- In SQL files, columns of user-defined alias types and indexes other than clustered and nonclustered (columnstore, spatial, XML) are left out and listed at the top of the file.
- `PRINT` messages are shown as `pdo_sqlsrv` reports them.
- MySQL 8 is not verified: no MySQL 8 server is available for the tests.
