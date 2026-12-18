# Phase 8B — CockroachDB driver and SSH tunnels (design)

Date: 2026-12-19. Status: approved by the user ("sigi aprob ang Phase 8B design"). Branch: `phase8b-cockroachdb-ssh`
(from `main` at d37d69b, after the Phase 8A merge).

## Intent

Phase 8 of the CLAUDE.md roadmap (§3, §4, §20) adds SQL Server, Oracle and CockroachDB,
SSH tunnelling and SSL configuration. 8A delivered SQL Server and TLS certificates. 8B
delivers the next two:

- **CockroachDB as a full engine.** A user with CockroachDB clusters gets the same explorer,
  query tab, data tab, designer, object editors, export and import as on PostgreSQL. The
  user wants to finish the roadmap, so 8B aims at the same reach as the other engines, with
  the real differences of CockroachDB documented rather than papered over.
- **SSH tunnels for every network engine.** Many production databases accept connections
  only from a bastion host reachable by SSH. A user enters the bastion's address and
  credentials in the connection dialog, and every connection to that database goes
  through it, without exposing the database port to the web server.

## Decisions made with the user

1. **Phase 8 split** (8A done): 8B is CockroachDB and SSH tunnels; 8C is Oracle.
2. **Direction approved** ("Oo, padayon"):
   - The dialog gets an SSH section: host, port, user, and a password or a private key (with
     or without passphrase). All secrets are encrypted at rest like the database password.
   - **Host key pinning.** The first test shows the SSH server's fingerprint for the user to
     confirm; the key is then pinned, and a changed key refuses the connection.
   - A tunnel per connection on a random local port, removed when the request ends. The key
     exists as a file only while the tunnel starts, like the TLS files of 8A.
   - The outbound network policy checks the SSH host. The database host is reached from
     the bastion, in the bastion's network.
   - CockroachDB gets the full reach, with its limits documented.
   - The user allowed downloading the CockroachDB binary (done: v26.4.3, SHA-256 checked,
     running as a throwaway single node in the scratchpad), and will enable the Windows
     OpenSSH Server and create a limited test account.
3. **Approaches picked: A for SSH, a subclass for CockroachDB** ("Oo, A ug subclass").

Points marked *(my call)* were not discussed. The user can override any of them.

## Approaches

### SSH tunnel

| | How | Trade-off |
|---|---|---|
| **A. OpenSSH client process per connection (picked)** | The app starts `ssh -N -L 127.0.0.1:<port>:<db host>:<db port>` with the OpenSSH client (`ssh.exe` on Windows, `/usr/bin/ssh` on Linux). The driver connects to the local port. The process is stopped when the connection closes. | OpenSSH does the crypto. There is no new PHP dependency and it works the same on Windows and Linux. It fits the existing lifecycle, in which every request opens its own connection. Costs one SSH handshake per request (about 0.2–1 s), and `ssh` must be an allowlisted executable. |
| B. Long-lived tunnel daemon | An artisan command under Supervisor keeps tunnels open across requests. | No handshake per request, but a daemon lifecycle, idle timeouts and shared ports. Secrets live in a long-running process. It could be added later on top of A. |
| C. phpseclib (pure PHP) | — | Not possible: phpseclib has no local port forwarding, and PDO needs a real TCP port in the same process. |

### CockroachDB

| | How | Trade-off |
|---|---|---|
| **A. `CockroachDbDriver extends PostgreSqlDriver` (picked)** | CockroachDB speaks the PostgreSQL wire protocol and most of `pg_catalog`. Override only what differs. | Shares about 2,600 lines of tested PostgreSQL code. Each override needs a test that proves the difference. |
| B. A separate driver on `AbstractPdoDriver` | — | Duplicates most of the PostgreSQL driver for little gain. |

## What the probes against CockroachDB v26.4.3 showed

Probed on the throwaway single node, through `pdo_pgsql`:

- **Same as PostgreSQL.** These work unchanged:
  - catalogs and functions: `pg_attribute`, `pg_index`, `pg_constraint`, `pg_proc`, `pg_trigger`, `pg_get_indexdef`, `pg_get_viewdef`, `obj_description`
  - transactions: savepoints (also after an error), `BEGIN READ ONLY`, `SET default_transaction_read_only`, `REPEATABLE READ`
  - session settings: `statement_timeout`, `lock_timeout`
  - statements: `ANALYZE`, `COMMENT ON`, `setval`
  - objects: functions and procedures (SQL and PL/pgSQL), triggers with `ALTER TABLE … DISABLE TRIGGER`, identity and stored generated columns
  - export reads: cursors inside a transaction
- **Different from PostgreSQL:**
  - **DDL in a transaction.** `autocommit_before_ddl` is on by default: a DDL statement commits the open transaction first. With it off, `CREATE TABLE` rolls back, but `ALTER COLUMN … TYPE` inside a transaction failed and left a paused schema-change job that blocked the table until cancelled.
  - **Cancellation.** `pg_cancel_backend` does not exist. Cancelling works with `CANCEL QUERY '<query_id>'`, with the id from `SHOW CLUSTER QUERIES`.
  - **Unavailable statements.** No `VACUUM`, no `EXPLAIN (FORMAT JSON)`, no `pg_total_relation_size`. `reltuples` is null.
  - **Tables without a primary key** get a hidden `rowid` column (`information_schema.columns.is_hidden = 'YES'`).
  - **Generated keys.** `SERIAL` is `unique_rowid()` (`serial_normalization = rowid`), so ids are about 1.2 × 10¹⁸, and `pg_get_serial_sequence` returns null.
  - **Integer values.** `pdo_pgsql` returns `INT8` as a PHP int, and JSON sends it to the browser as a number. That changes every value beyond 2⁵³: a real problem for every `SERIAL` key.
  - **Materialized views and type changes are background jobs.** Creating a materialized view runs as a schema-change job, and `statement_timeout` cancelled one.
  - **Version reporting.** `server_version_num` reports `180000`, a PostgreSQL 18 imitation; `SHOW crdb_version` gives the real version.
  - **Large transactions.** 300,000 rows in one transaction, with a savepoint per 500-row batch, committed in 9 s.

## Goals

- `CockroachDB\CockroachDbDriver extends PostgreSqlDriver`, registered for
  `DatabaseType::CockroachDB`. It is available when `pdo_pgsql` is loaded. It implements
  everything the PostgreSQL driver implements; where CockroachDB cannot, the feature is not
  offered and the docs say so.
- CockroachDB **v24.1 and later** *(my call: the oldest release still supported by Cockroach
  Labs in 2026)*. Tested on v26.4.3. Older versions are refused at connect with a message.
- SSH tunnels for MySQL, MariaDB, PostgreSQL, SQL Server and CockroachDB. SQLite never.
- Integers beyond ±2⁵³ reach the browser as text on every engine, not only CockroachDB
  *(my call: a shared fix; today a PostgreSQL `bigint` beyond 2⁵³ is silently changed in the
  grid too)*.
- Every feature is proven against a real server before it is offered.

## Non-goals (8B)

- Oracle (8C).
- **SSH features.** Long-lived or shared tunnels (approach B), jump chains (`ProxyJump`), SSH agent forwarding, keys held by an SSH agent, and keyboard-interactive or one-time-code authentication.
- **CockroachDB features.** Multi-region administration, changefeeds, zone configs, `IMPORT INTO`/`BACKUP` jobs (backups are Phase 9), and CockroachDB Cloud's single-sign-on.
- A CockroachDB cluster with more than one node in the tests.

## Anti-goals (failures even if it "works")

- **Secrets exposed.** A password, private key or passphrase shows up on a command line (visible in process lists), in a log, an exception, a response, the jobs table or the audit log.
- **The host key not checked.** A tunnel connects to an SSH server whose host key was not checked: a man-in-the-middle could read the database traffic. There is no "accept any host key" setting.
- **Orphaned tunnels.** A tunnel process outlives the request or job that started it, or piles up over time.
- **The network policy bypassed.** SSH lets a user reach hosts the policy forbids, for example a cloud metadata address through a bastion run by the attacker or the user.
- **CockroachDB pretending to be PostgreSQL.** A feature that silently behaves differently is wrong: for example, a designer plan shown as atomic when CockroachDB commits each statement, or an id changed in the grid.
- **Repeated or lost rows on retry.** A CockroachDB transaction retry repeats or loses part of an import or an edit.

## Constraints

- PHP 8.2 (XAMPP ZTS), Laravel 12, `pdo_pgsql` loaded per process. `php.ini` is not changed.
- `symfony/process` (already a Laravel dependency) starts the processes. There are no new
  Composer or npm dependencies.
- Process execution, as CLAUDE.md §11 requires:
  - an argument list only, never a shell
  - an allowlisted executable path
  - validated arguments, so no value may start with `-`
  - timeouts
  - secrets passed by file or environment, never as arguments
- Tests create and drop only `dbstudio_it_*` databases. They create no accounts on the
  user's servers; CockroachDB test users exist only on the throwaway node.
- The SSH test server and its account are set up by the user (steps below).

## Design

### 1. SSH tunnel settings (storage, API, dialog)

- **Storage.** New columns on `connection_profiles`:
  - `ssh_enabled` (bool)
  - `ssh_host`, `ssh_port` (default 22) and `ssh_username`, in plain text
  - `ssh_auth` (`password` | `key`)
  - `ssh_password`, `ssh_private_key` and `ssh_passphrase`, encrypted like `password`, and `$hidden`
  - `ssh_host_key`: the pinned public key line, e.g. `ssh-ed25519 AAAA…` (public, plain)
  - `ssh_host_key_fingerprint`: SHA-256, shown in the dialog
- **API.** The connection settings accept `ssh.enabled`, `ssh.host`, `ssh.port`,
  `ssh.username` and `ssh.auth`, plus the secrets `ssh.password`, `ssh.privateKey` and
  `ssh.passphrase`.
  - **Secrets.** They follow the keep / replace / remove rules of the password: omitted keeps the stored value, `null` removes it. Responses carry only `hasSshPassword`, `hasSshKey`, `hasSshPassphrase`, the host key fingerprint and its algorithm.
  - **Validation.** The host follows the existing host pattern. The port is 1–65535 and must be allowed by policy (below). The username matches `^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$`, so it never starts with `-`.
  - **Private keys.** A key must be an OpenSSH or PEM private key, at most 16 KB. Whether a passphrase opens it is checked at test time by `ssh` itself *(my call: PHP's OpenSSL cannot read OpenSSH-format keys)*.
- **Pinning.** Changing `ssh.host` or `ssh.port` clears the pinned key. The pinned key
  changes only through the trust step below, never silently.
- **Dialog.** A "SSH" section under the connection fields:
  - **Fields.** "Use SSH tunnel" (a switch), Host, Port, User, Authentication (Password / Private key), and the secret fields with the 8A pattern ("stored", Replace, Remove).
  - **Host key status.** "Not verified yet: Test the connection to see the server's key", or "Trusted: ED25519 SHA256:…" with **Forget key**.
  - **Hidden for SQLite.** The section is not shown for SQLite.
  - The "SSH tunnels arrive in Phase 8B" note goes.
- **Audit.** `connection.update` records which SSH fields changed, never their values. Trusting and forgetting a host key are audited as `connection.ssh_host_key_trusted` / `…_forgotten`, with the fingerprint.

### 2. Host key trust

- **Test without a pinned key.** Test (in the dialog or on a saved profile) on a profile
  with SSH and no pinned key first reads the server's host key:
  - `ssh-keyscan -T <timeout> -p <port> -t ed25519,ecdsa,rsa -- <host>`, run as an allowlisted executable with an argument list.
  - The host is the one the policy authorised (the resolved address, as in §3), so DNS cannot change between scan and connect.
- **What the user sees.** The test then stops with the result `ssh_host_key_unverified`:
  the key type and SHA-256 fingerprint, and the instruction to compare it with the
  server's. With **Trust this key** the browser sends the fingerprint back, and the
  server stores the key only if a fresh scan still returns a key with that fingerprint.
  Then the test runs normally.
- **Unsaved connections** *(my call)*. The dialog's Test on settings without a profile
  keeps no state on the server.
  - **Trusting in the dialog.** Trust this key repeats the test with
    `ssh.trustedFingerprint`. The server scans again and, if the fingerprint matches, uses
    that key for this test only.
  - **Saving.** The save request carries the same `ssh.trustedFingerprint`, and the server
    scans once more before storing the key.
  - **The rule.** The browser never sends a key, only a fingerprint the user confirmed, and
    every stored key comes from a scan made by the server.
- **Several keys.** When the server offers several key types, the first of ed25519, ecdsa,
  rsa is pinned *(my call)*.
- **At connect.** `ssh` gets a temporary `known_hosts` holding only the pinned key, under
  a fixed `HostKeyAlias=dbstudio-tunnel` (the file holds only this one key), with `StrictHostKeyChecking=yes`. The user's and the
  system's known_hosts files are never read or written.
- **A changed key.** A changed key fails with `ssh_host_key_changed`: "The SSH server's
  host key changed. If you expected this, forget the stored key and test again." Nothing
  reconnects until the user forgets the key.

### 3. Network policy

- **The SSH host and port** go through `ConnectionPolicy::authorize` as the database
  host does today: the same blocked ranges, loopback and private rules, and resolution
  pinning.
- **SSH ports.** A new `DB_CONNECTIONS_SSH_ALLOWED_PORTS` lists the ports SSH may use.
  The default is 22 plus the ports in `DB_CONNECTIONS_ALLOWED_PORTS` *(my call)*.
- **The database port behind the tunnel** is checked against the same port rule as a
  direct connection (`DB_CONNECTIONS_ALLOWED_PORTS` and the engine defaults), so SSH does
  not open ports the deployment did not allow. An IP literal behind the tunnel is also
  checked against `blocked_cidrs` *(my call: security first; a setup that needs another
  port adds it to the allow list)*.
- **The database host behind the tunnel** is not resolved by the web server: the bastion
  resolves it. It must still pass the host syntax check, and an IP literal in the
  always-blocked ranges (cloud metadata, link-local, `0.0.0.0/8` and the rest of
  `ALWAYS_BLOCKED`) is refused. A host name is allowed. Loopback and private addresses
  are allowed behind a tunnel, since reaching the bastion's own database is the point.
  This is documented as the trust the user places in the bastion they configure
  *(my call)*.
- **Feature switch.** SSH can be switched off for the whole deployment with
  `DB_CONNECTIONS_SSH_ENABLED=false`. The dialog then hides the section and saved tunnels
  are refused with a message *(my call: on by default)*.

### 4. The tunnel process

- **New services.** `App\Services\Database\Ssh\SshTunnel` (one running tunnel) and
  `SshTunnelFactory`. `DatabaseConnectionManager::prepare` opens the tunnel when
  `$config->ssh` is set. The driver gets a config whose host is `127.0.0.1` and whose port
  is the tunnel's local port. Two values stay with the original database host:
  - **the TLS host name check**, see below
  - **the connection fingerprint**, which includes the SSH settings and the pinned key
- **Command.** The tunnel starts this argument list, with no shell:

  ```
  <ssh> -N -T -F <empty config file> -o BatchMode=<yes for keys without passphrase, else no> -o NumberOfPasswordPrompts=1 -o StrictHostKeyChecking=yes
    -o UserKnownHostsFile=<temp file> -o GlobalKnownHostsFile=<empty file> -o HostKeyAlias=dbstudio-tunnel
    -o IdentitiesOnly=yes -o IdentityFile=<temp key file or none> -o PreferredAuthentications=<publickey|password>
    -o PubkeyAuthentication=<yes|no> -o PasswordAuthentication=<yes|no> -o KbdInteractiveAuthentication=no
    -o ExitOnForwardFailure=yes -o ConnectTimeout=<connect timeout> -o ServerAliveInterval=15 -o ServerAliveCountMax=2
    -o ControlMaster=no -o PermitLocalCommand=no -o ProxyCommand=none -o ForwardAgent=no -o ForwardX11=no
    -o ClearAllForwardings=no -L 127.0.0.1:<local port>:<db host>:<db port> -p <ssh port> -l <user> -- <ssh host>
  ```

  `-F` with an empty file means no user config is read.
- **Secrets.**
  - **Private key.** Written with `TlsFiles` from 8A: random names, created exclusively, mode 0600 on Linux, deleted in `finally` once the tunnel is up or has failed. A passphrase is given through askpass.
  - **Password and passphrase: askpass.** They reach `ssh` through `SSH_ASKPASS` with `SSH_ASKPASS_REQUIRE=force` (OpenSSH ≥ 8.4: 9.5 on this machine). The helper is `resources/ssh/askpass.php`, behind a `.cmd` wrapper on Windows. It prints an environment variable set only on the `ssh` process. It exits non-zero after a second prompt, so a wrong password fails at once instead of prompting again.
  - **Never in the arguments.** No secret is ever an argument.
  - **To prove early.** Whether Windows OpenSSH runs a `.cmd` askpass must be proven in the first SSH task. If it cannot, password authentication over SSH is offered on Linux only and the dialog says so on Windows.
- **Local port.** Bind `127.0.0.1:0`, read the port, close it, start `ssh`. Up to three
  retries if `ExitOnForwardFailure` reports the port taken.
- **Readiness.** The tunnel is up when the local port accepts a connection. If `ssh` exits
  first, or the connect timeout passes, the start fails.
- **Errors.** `ssh`'s stderr is mapped to these codes:
  - `ssh_auth_failed`: "Permission denied"
  - `ssh_host_key_changed`: "REMOTE HOST IDENTIFICATION HAS CHANGED", "Host key verification failed"
  - `ssh_unreachable`: "Connection refused", "timed out", "Could not resolve"
  - `ssh_forward_failed`: "open failed" / "administratively prohibited" from the bastion, i.e. the database host is unreachable from it or forwarding is disabled
  - `ssh_failed`: anything else

  The message names the SSH host, never a secret. Raw stderr is sanitized
  (`ErrorMessageSanitizer`) before it reaches a log.
- **One tunnel per profile per request** *(my call)*. PostgreSQL and CockroachDB open a
  connection per database, so the manager shares one tunnel between the entries of the
  same profile. Tunnels are keyed by profile id plus a fingerprint of the SSH settings and
  pinned key, counted by reference, and stopped when the last entry closes.
- **Lifetime.** Each tunnel belongs to the manager's connection entries that use it.
  - **Closed** with the driver by `close()`/`disconnectAll()`, by `__destruct`, and at the end of each request and queue job, which already disconnect everything.
  - **Stopping.** SIGTERM, then a kill after 2 s.
  - **Orphans.** Every tunnel writes `storage/app/private/ssh/<random>.pid` with its process id and start time. A process dying hard (a fatal error, a killed worker) would leave a tunnel behind, so the existing hourly `exports:prune` stops `ssh` processes from pid files older than the import timeout plus a margin, and deletes the files. It checks that the process is still an `ssh` from our command before stopping it *(my call)*.
- **Cancelling a query.** A cancel request from another HTTP request opens its own
  connection, and so its own tunnel. The PostgreSQL child-process cancel and the SQL Server
  `KILL` path both connect through the config they are given, so they need no change.
- **TLS over a tunnel.** The driver connects to 127.0.0.1, so a certificate check against
  the original host name needs engine support:
  - **PostgreSQL and CockroachDB.** libpq takes `host=<original host> hostaddr=127.0.0.1 port=<local>`: `verify_full` checks the original name. All modes are offered.
  - **MySQL and MariaDB.** PDO has no option for the name to check, so `verify_full` over a tunnel is refused with a clear message. `require` (encrypted, unverified) and `verify_ca` where the engine has it remain.
  - **SQL Server.** ODBC Driver 17 has no `HostNameInCertificate`, so `verify_full` over a tunnel is refused. `require` remains.

  This is a refusal at save and test time, not a silent downgrade.
- **Executables.** Config `database-connections.ssh.binary` and `.keyscan_binary`
  (env `DB_CONNECTIONS_SSH_BINARY` and `DB_CONNECTIONS_SSH_KEYSCAN_BINARY`):
  - **Default.** `C:\Windows\System32\OpenSSH\ssh.exe` on Windows, `/usr/bin/ssh` elsewhere.
  - **Checks.** The path must be absolute and an existing file, and its base name must be `ssh` / `ssh-keyscan` (plus `.exe`).
  - **Missing.** The engine catalogue says "SSH client not found" and the dialog disables the section.

### 5. CockroachDB driver

- **Connection.** DSN as PostgreSQL. The version comes from `SHOW crdb_version`, and versions before 24.1 are refused. `application_name = 'DB Studio'`.
- **TLS.** Modes disable, prefer, require, verify_ca, verify_full with uploaded CA, client certificate and key, the same libpq parameters as PostgreSQL. A secure cluster needs TLS for password logins. The engine catalogue's TLS modes for CockroachDB change from [disable, prefer] to these.
- **Query execution.** The PostgreSQL path: statement splitting, bound parameters, `statement_timeout`, read-only sessions (proven).
- **Transaction retries.** SQLSTATE 40001 ("restart transaction") on a statement run outside an explicit transaction is retried once by the server itself. In the SQL editor the error is shown as it is, with its hint *(my call: no client retry loop; retrying the user's statements could run their side effects twice)*.
- **Cancellation.** Query cancellation through `SHOW CLUSTER QUERIES` (by `session_id`, read after connecting) and `CANCEL QUERY` from a second connection. It is reported only when the login may cancel: its own queries always, others' with `CANCELQUERY`. Proven on v26.4.3.
- **Explain.** Offered: `EXPLAIN` returns text rows, which the query tab shows like any result.
- **Introspection.** The PostgreSQL catalog queries where they work (probed). Overrides where they don't:
  - row estimates come from `crdb_internal.table_row_statistics` or are absent, not `reltuples`
  - sizes are not shown
  - `rowid` is a hidden column: shown in the structure tab as hidden, not in the data grid unless needed as the key
  - the `crdb_internal`, `pg_extension` and `information_schema` schemas count as system schemas
- **Values.** Everything the PostgreSQL driver does, plus integers beyond ±2⁵³ as text (shared fix, §8). `STRING`, `BYTES`, `JSONB`, `INET`, `UUID`, `GEOMETRY` (as text), arrays, `INTERVAL` and `TIMESTAMPTZ` are shown as PostgreSQL shows them.
- **Data editing.** As PostgreSQL. A table without a primary key uses the hidden `rowid` as its key, so its rows can be edited and deleted *(my call: the alternative is a read-only grid)*.
- **Table designer.**
  - **Statement by statement.** DDL is not transactional by default (`autocommit_before_ddl`), so the driver does not report `TransactionalDdl`. A plan runs statement by statement, like the MySQL family. The preview warns that a failure leaves the earlier statements applied, using the existing non-transactional path of 6A.
  - **Defaults and keys.** Statements use CockroachDB types (`INT8`, `STRING`, `BYTES` read back as PostgreSQL names are fine). A primary key change uses `ALTER TABLE … ALTER PRIMARY KEY USING COLUMNS (…)`.
  - **Column type changes are applied on their own** *(my call)*. A plan that changes a column's type and anything else is refused with "Apply the type change on its own", so the user applies the two separately. The reason is the paused-job failure probed.
  - **Not offered:** changes CockroachDB refuses, such as an identity added to an existing column. They are locked with a reason, as 6A locks unsupported changes.
- **Objects.**
  - **Editable:** views, materialized views, functions and procedures (SQL and PL/pgSQL), and triggers with enable/disable, through the PostgreSQL planner.
  - **Saves stay atomic** *(my call)*. The PostgreSQL planner drops and recreates an object that cannot be replaced, so a save runs with `SET LOCAL autocommit_before_ddl = off` inside its transaction; the probe showed a `CREATE` then rolls back. An integration test per kind proves that a failed save keeps the old object. A kind for which this cannot be proven is saved as non-atomic, with the designer's warning.
  - **Not offered:** rename where CockroachDB refuses it. Each kind is proven by an integration test before it is offered.
  - **Sequences** are listed, as PostgreSQL lists them.
- **Maintenance.** Analyze runs `ANALYZE`; Optimize and Vacuum are not offered.
- **Export.**
  - **Snapshot.** One read-only transaction at a fixed time, `BEGIN TRANSACTION AS OF SYSTEM TIME '-1us'` *(builder: prove that it is consistent and never restarts; otherwise use REPEATABLE READ READ ONLY)*. The documented limit: an export must finish within the table's garbage-collection window, `gc.ttlseconds`, 4 hours by default.
  - **Reading and SQL files.** Cursors as PostgreSQL. SQL files use PostgreSQL syntax that CockroachDB accepts, and `unique_rowid()` defaults are kept.
- **Import.** The PostgreSQL path: one transaction, a savepoint per batch, proven at 300,000 rows. A retry error (40001) during an import fails the import with a clear message and keeps nothing *(my call: no partial retry inside the transaction)*. Sequences move forward as on PostgreSQL. `unique_rowid()` needs nothing.

### 6. Profiles saved as PostgreSQL that point at CockroachDB

Before 8B, a CockroachDB server could only be saved as PostgreSQL. Such a profile would
behave wrongly: designer plans shown as atomic, `VACUUM` offered, ids changed. The
PostgreSQL driver therefore checks `version()` at connect. When it reports CockroachDB, it
refuses with "This server is CockroachDB. Edit the connection and choose CockroachDB as
its type." *(my call: one edit fixes it, while a warning would leave every anti-goal in
place)*.

### 7. Engine catalogue and UI

- CockroachDB is "Ready" when `pdo_pgsql` is loaded. SSH is shown per engine when the SSH client is found and SSH is enabled.
- The explorer for CockroachDB lists databases, then schemas, then object groups, as for PostgreSQL. Types not offered are not listed.
- The Welcome tab says 8B is done when it is.

### 8. Integers beyond 2⁵³ (all engines)

`AbstractPdoDriver` turns any PHP int outside ±9,007,199,254,740,991 into its decimal
text before results, table pages and exports leave the driver. Exports keep writing it as a
number in SQL and as text in CSV/JSON. The grid shows it as a number-aligned value, and
edits send it back as text. Already true for SQL Server; this extends it to every engine.

## Test setup (done by the user, with exact steps from the builder)

1. **OpenSSH Server on Windows**, in an administrator PowerShell:
   `Add-WindowsCapability -Online -Name OpenSSH.Server~~~~0.0.1.0`, then
   `Start-Service sshd`. Port 22 on 127.0.0.1 is enough.
2. **A local Windows account `dbstudio_ssh`** with a password. The account is limited: a
   standard user, used only for the tests. Its details go into `.env.testing` as
   `DB_IT_SSH_HOST/PORT/USERNAME/PASSWORD`.
3. **A test key pair** made by the builder with `ssh-keygen` into a folder outside the
   repository. The builder gives the exact command to append the public key to
   `C:\Users\dbstudio_ssh\.ssh\authorized_keys`, and `DB_IT_SSH_KEY` points at the private
   key. A second key with a passphrase is added too (`DB_IT_SSH_KEY_PASSPHRASE*`).
4. **CockroachDB** is run by the builder as a throwaway node in the scratchpad: insecure
   for most tests, and a secure node with `cockroach cert` certificates for the TLS and
   password tests. `DB_IT_COCKROACH_*` goes in `.env.testing`. Nothing is installed as a
   service.

## Testing

- **CockroachDB contract.** `CockroachDbDriverTest extends NetworkDriverIntegrationTestCase` and uses every shared integration trait the PostgreSQL test uses:
  - lifecycle, metadata and query execution
  - record editing, schema editing and object editing
  - export, import and round trips with 300,000 rows
  - TLS

  Each difference above gets its own test: DDL statement by statement, `rowid` keys, `unique_rowid()` ids kept exact, cancellation, no Vacuum, `AS OF SYSTEM TIME` export.
- **SSH unit tests:** the argument list built with no secret in it, rejection of values starting with `-`, the mapping of `ssh` errors to codes, port selection, and pid-file pruning.
- **SSH integration tests** against the user's OpenSSH Server, for PostgreSQL and MariaDB through the tunnel, at least:
  - password and key authentication, and a key with a passphrase
  - an unknown host key stops with its fingerprint; trusting it connects
  - a changed host key is refused
  - a wrong password fails fast
  - forwarding to a closed port reports `ssh_forward_failed`
  - the tunnel process is gone after the request
  - the key file is deleted
  - no secret appears in the exception, the log or the response
- **Feature tests:** SSH settings validation and keep / replace / remove, the policy for the SSH host and the host behind it, audit entries, and responses without secrets.
- **Browser** on port 8001 with the worker: a CockroachDB connection (explorer, query, edit, designer, object, export, import), and a PostgreSQL connection through SSH including the trust step. The user signs in.
- **Final review** by a fresh reviewer on the most capable model, then one fix pass.

## Known limits to document

- **SSH.**
  - One SSH handshake per request.
  - No jump hosts, agent or keyboard-interactive authentication.
  - `verify_full` over a tunnel only on PostgreSQL and CockroachDB.
  - The database host is resolved by the bastion.
  - Password authentication over SSH depends on the askpass proof (Linux only if Windows fails).
- **CockroachDB.**
  - Designer plans are not atomic.
  - Column type changes run alone.
  - No Vacuum or Optimize.
  - No table sizes.
  - An export must finish within the GC window.
  - 40001 retry errors are shown, not retried.
  - v24.1 or later.
- **MySQL 8** is still unverified.

## Left to the builder

- The exact catalog query overrides for CockroachDB, each backed by a probe.
- Whether `AS OF SYSTEM TIME` or `REPEATABLE READ READ ONLY` gives the export snapshot (above).
- The Windows askpass proof, and the Linux-only fallback if it fails.
- How the dialog lays out the SSH section, within the 8A dialog's style.
- The split into tasks, with SSH and CockroachDB independent enough to be built in either
  order.
