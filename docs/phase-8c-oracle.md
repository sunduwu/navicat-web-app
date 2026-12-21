# Phase 8C — Oracle Database (core)

Phase 8C adds Oracle Database 12.2 or later as an engine, through PHP's `pdo_oci` extension: connections (by service name or SID, directly or through an SSH tunnel), the explorer, the SQL editor and the data tab with record editing. The table designer, the object editor, export and import are not part of this phase for Oracle: they are refused with a clear message.

> **Untested on a real server.** This driver was built without an Oracle server to test against. Everything that can be checked without one has unit tests (the connect descriptor, error codes, the SQL splitter, the read-only guard, paging and filter SQL, value conversion, the dictionary queries and the record-editing SQL). The real-server tests are written and ready (`tests/Integration/Drivers/OracleDriverTest.php`) but are skipped until a server is configured. The connection dialog and the engine list mark Oracle as untested on a real server.

## Requirements

- **Oracle Database 12.2 or later.** Older servers are refused when connecting: `Oracle 12.2 or later is required.` Cancelling a running statement needs 18c or later (below).
- **Oracle Instant Client** (Basic or Basic Light, 19c or later recommended) on the web server and on the queue worker.
- **The `pdo_oci` extension**, built against that Instant Client. It ships with PHP up to 8.3; from PHP 8.4 it is a PECL extension (`pecl install pdo_oci`).

Until `pdo_oci` is loaded, the connection dialog lists Oracle as unavailable (`PHP extension pdo_oci missing`).

### Instant Client on Windows

1. Download the Instant Client Basic package (x64, the version matching your PHP's bitness) from Oracle and unzip it, e.g. to `C:\oracle\instantclient_19_x`.
2. Add that folder to the system `PATH` (for the web server's service account too) and restart the web server.
3. Enable the extension in `php.ini`: `extension=pdo_oci` (on XAMPP the DLL is `ext\php_pdo_oci.dll`). For a CLI run without changing `php.ini`: `php -d extension=pdo_oci …`.
4. Check: `php -m` lists `PDO_OCI`. An error about `OCI.dll` means the Instant Client is not on the `PATH` or has the wrong bitness.

### Instant Client on Linux

1. Install the Instant Client Basic and SDK packages (RPM or ZIP) from Oracle, e.g. under `/opt/oracle/instantclient_19_x`.
2. Register its libraries: `echo /opt/oracle/instantclient_19_x > /etc/ld.so.conf.d/oracle-instantclient.conf && ldconfig` (the Debian/Ubuntu packages need `libaio1`).
3. Build the extension: up to PHP 8.3 with `--with-pdo-oci=instantclient,/opt/oracle/instantclient_19_x`; from PHP 8.4 `pecl install pdo_oci` and answer `instantclient,/opt/oracle/instantclient_19_x`.
4. Add `extension=pdo_oci` to the PHP-FPM and CLI configuration and restart PHP-FPM and the queue workers.

## Connecting

In the connection dialog choose **Oracle Database**, then:

- **Host** and **Port** (1521 by default).
- **Connect by**: **Service name** (the default, e.g. `ORCLPDB1` or `FREEPDB1`) or **SID** (older non-CDB databases). The name may contain letters, digits, `_ $ # . -` and must start with a letter; anything else is refused before connecting.
- **User name** and **Password**. The explorer shows the schemas the login can see; the login's own schema is the default.

The app builds the connect descriptor itself (`(DESCRIPTION=… (CONNECT_DATA=(SERVICE_NAME=…)))`) with the connect timeout and no retries, and checks the host against the same network rules as every engine. `tnsnames.ora` aliases, LDAP names and Easy Connect strings typed into the name field are not used.

**TLS (TCPS)** is not offered: it needs an Oracle wallet on the web server. Use an **SSH tunnel** for an encrypted path (see [phase-8b-cockroachdb-ssh.md](phase-8b-cockroachdb-ssh.md)).

## The SQL editor: Oracle's COMMIT model

Autocommit is off, as in Oracle's own tools:

- A change (INSERT, UPDATE, DELETE, MERGE, a PL/SQL block) stays pending until a `COMMIT` **in the same run**. Whatever a run leaves uncommitted is rolled back when the run ends, and the results say so: *Changes not committed in this run were rolled back: add COMMIT to keep them.* The status bar shows **Oracle: changes need COMMIT** on an Oracle query tab.
- DDL (CREATE, ALTER, DROP, TRUNCATE, GRANT…) commits on its own, and commits pending changes before it, **also when the DDL itself then fails**. When that happens the statement's messages (or its error) say *Oracle committed the earlier changes when it ran the DDL statement.* The app checks this with the server before and after each DDL statement.
- PL/SQL units (`CREATE PROCEDURE|FUNCTION|PACKAGE [BODY]|TRIGGER|TYPE`) and anonymous blocks end with a line holding only `/`, as in SQL\*Plus and SQL Developer. Semicolons inside them do not split the script. `q'[…]'` quoting is understood.
- A unit created with compilation errors is reported as **failed**, with the errors Oracle recorded (`line:position text`, from `ALL_ERRORS`, at most 20).

## The data tab

- Pages use `OFFSET … ROWS FETCH NEXT … ROWS ONLY`. Unsorted pages have no ORDER BY (the server's order), as on the other engines.
- The search and the text filters ignore case (`UPPER(…) LIKE UPPER(?)`); `%` and `_` typed by the user are literal.
- Dates and timestamps are shown and edited as ISO text (`YYYY-MM-DD HH24:MI:SS`, timestamps with 6 fractional digits and the zone). The session sets these formats when it connects.
- **Empty string = NULL.** Oracle stores `''` as NULL. Saving an empty string in the grid is refused with *Oracle stores an empty string as NULL.*; use **Set to NULL**. The *is empty* filter finds NULLs.
- **Large values.** A CLOB up to 1 MiB is shown as text; a longer CLOB, and every BLOB, is shown as a binary value with its size and a preview (the rest is counted, not loaded). Counting stops at 16 MiB: for larger LOBs the size shown is a lower bound. Filters and the search look at the first 1000 characters of a CLOB and never match BLOB, LONG, LONG RAW or BFILE columns.
- **Read-only columns:** identity columns, LONG and LONG RAW, INTERVAL types, ROWID/UROWID, and types `pdo_oci` cannot fetch (object types, XMLTYPE, BFILE, SDO_GEOMETRY…). Values of the last group are shown as *(TYPE value not shown)*.
- Rows are edited by primary key, or by a NOT NULL unique key; never by ROWID. A row of defaults only cannot be inserted (*Oracle needs at least one value to insert a row.*).

## Read-only mode

Users without the modify permissions run statements read-only. On Oracle:

- Only `SELECT` and `WITH` statements run (not `WITH FUNCTION` / `WITH PROCEDURE`); anything else is refused before it reaches the server: *Read-only mode runs SELECT statements only on Oracle.*
- Each statement runs inside `SET TRANSACTION READ ONLY`, rolled back afterwards. That stops ordinary writes made by functions a SELECT calls, but **not** a function declared `PRAGMA AUTONOMOUS_TRANSACTION`: it runs in its own transaction and can change data from a SELECT.
- So read-only mode in the app is not enough on its own: give users who should only read an Oracle login that only has read privileges (SELECT grants, no EXECUTE on packages that write). A least-privilege login is the real protection (CLAUDE.md §13).

## Timeouts and cancelling

- **Statement timeout:** set through `PDO::OCI_ATTR_CALL_TIMEOUT` when the PHP build has it (the PHP 8.2.12 Windows DLL has it), in milliseconds, from the connection's query timeout. A statement over the limit ends with ORA-03156 and is reported as a timeout. On a build without it, statements run until the server or PHP's own limit stops them.
- **Cancel** (the Stop button) uses `ALTER SYSTEM CANCEL SQL 'sid, serial#'` from a second connection. It is offered only when the server is 18c or later, the login can read `V$SESSION` and holds the `ALTER SYSTEM` privilege; otherwise the button is unavailable.

## What is not offered for Oracle

The table designer, the object editor, export and import are marked unavailable or left out of the menus for Oracle connections (*… is not available for Oracle Database yet.*). The Structure tab shows columns, indexes and foreign keys read-only, and procedures, functions and triggers open as read-only text. The server refuses these features too, whatever the browser sends.

## Explorer

Schemas (Oracle-maintained ones marked as system), tables, views, materialized views, procedures, functions and triggers of the chosen schema, from the `ALL_*` dictionary views (only what the login may see). Dropped tables in the recycle bin are left out. Row counts are `NUM_ROWS` from the last statistics. Routine and trigger definitions come from `DBMS_METADATA.GET_DDL`, or from `ALL_SOURCE` when the login may not use it. Invalid routines are marked *Invalid: it does not compile.* View definitions are not shown.

## Running the integration tests

They need a scratch login on an Oracle 12.2+ server (Oracle Database Free in a container works). The login needs `CREATE SESSION`, `CREATE TABLE`, `CREATE VIEW`, `CREATE PROCEDURE` and a quota on its default tablespace. The tests create only `DBSTUDIO_IT_<run>_*` objects in the login's own schema and drop exactly the objects they created.

Add to `.env.testing` (gitignored):

```
DB_IT_ORACLE_HOST=127.0.0.1
DB_IT_ORACLE_PORT=1521
DB_IT_ORACLE_SERVICE=FREEPDB1
DB_IT_ORACLE_USERNAME=
DB_IT_ORACLE_PASSWORD=
```

Then run `php -d extension=pdo_oci vendor/bin/phpunit tests/Integration/Drivers/OracleDriverTest.php`. Without these settings or without `pdo_oci`, every test is skipped with *Oracle test server not configured: set DB_IT_ORACLE_\* in .env.testing.*

## Known limits

- Untested against a real Oracle server (above); the first real run may find differences in how `pdo_oci` reports types, LOBs and errors.
- Needs the Oracle Instant Client; `pdo_oci` is PECL from PHP 8.4.
- No TLS (use the SSH tunnel). No table designer, object editor, export or import for Oracle yet.
- An Oracle listener can redirect the client to another host and port; the Instant Client follows it outside the app's connection policy. Allow only trusted Oracle hosts (`DB_CONNECTIONS_ALLOWED_HOSTS`).
- A function declared `PRAGMA AUTONOMOUS_TRANSACTION` can change data even in read-only mode: read-only users need a read-only Oracle login.
- Read-only mode runs SELECT and WITH only; each statement in its own read-only transaction.
- The statement timeout depends on the PHP build having `PDO::OCI_ATTR_CALL_TIMEOUT`; cancelling needs 18c, `ALTER SYSTEM` and `V$SESSION`.
- Changes in the SQL editor need COMMIT in the same run; DDL commits on its own; an empty string is NULL; unsupported types are read-only.
- One "database" per connection: the service it connects to. Pluggable databases are separate connections.
