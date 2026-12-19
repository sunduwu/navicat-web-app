# Phase 8B — CockroachDB driver and SSH tunnels Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** CockroachDB with the same reach as PostgreSQL, and SSH tunnels with a pinned host key for every network engine.

**Architecture:** SSH settings are stored encrypted on `connection_profiles` and carried in `SshTunnelConfig`. When a config has SSH, `DatabaseConnectionManager` asks `Ssh\SshTunnelFactory` for a tunnel, an OpenSSH `ssh -N -L` process started by `symfony/process` with an argument list. It then hands the driver a config carrying a `TunnelEndpoint`. `CockroachDB\CockroachDbDriver extends PostgreSqlDriver` and overrides only what the probes showed differs; the PostgreSQL methods it needs become `protected`.

**Tech Stack:** Laravel 12, PHP 8.2 (XAMPP, ZTS x64), `pdo_pgsql`, CockroachDB v26.4.3 (throwaway node), Windows OpenSSH 9.5 (client, and the server the user installs), `symfony/process`, PHPUnit 11, Larastan 8, Pint, Vue 3 + TypeScript, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-19-phase-8b-cockroachdb-ssh-design.md`

## Global Constraints

- PHP extensions per process, never in `php.ini`: `php -d extension=pdo_pgsql -d extension=zip [-d extension=pdo_sqlsrv_82_ts_x64] …`.
- No new Composer or npm dependency.
- Processes run from an argument list only, never through a shell. The executables are `database-connections.ssh.binary` / `.keyscan_binary`: absolute paths whose base name is `ssh` / `ssh-keyscan` (`.exe` allowed). No argument value may start with `-`, and there are timeouts.
- **Secrets.** SSH passwords, private keys and passphrases never appear in arguments, responses, logs, exceptions, the jobs table or the audit log.
  - Keys: written with `TlsFiles` (8A) and deleted in `finally`.
  - Passwords and passphrases: passed through `SSH_ASKPASS` with `SSH_ASKPASS_REQUIRE=force` and an environment variable set on the `ssh` process only.
- **Host keys.** `StrictHostKeyChecking=yes` always, with a temporary `known_hosts` that holds only the pinned key, under `HostKeyAlias=dbstudio-tunnel`. There is no "accept any key" path.
- **Tests and test settings.**
  - Tests create and drop only `dbstudio_it_*` databases and files, and create no accounts on the user's servers.
  - CockroachDB tests: `DB_IT_COCKROACH_HOST/PORT/USERNAME/PASSWORD` (insecure node) and `DB_IT_COCKROACH_TLS_*` (secure node).
  - SSH tests: `DB_IT_SSH_HOST/PORT/USERNAME/PASSWORD`, `DB_IT_SSH_KEY` and `DB_IT_SSH_KEY_ENCRYPTED` + `DB_IT_SSH_KEY_PASSPHRASE`.
  - Tests skip with a message when their settings are missing.
- CockroachDB v24.1 or later; older versions are refused at connect.
- **Error codes.** SSH errors: `ssh_auth_failed`, `ssh_host_key_unverified`, `ssh_host_key_changed`, `ssh_unreachable`, `ssh_forward_failed`, `ssh_failed`. The changed-key message: "The SSH server's host key changed. If you expected this, forget the stored key and test again."
- **Exact messages.**
  - A profile saved as PostgreSQL that reaches CockroachDB: "This server is CockroachDB. Edit the connection and choose CockroachDB as its type."
  - A CockroachDB designer plan with a type change plus anything else: "Apply the type change on its own".
- Commit only when the user asks (user rule); tasks end uncommitted. MySQL 8 stays unverified.

## Review Focus

1. **A tunnel left running.** A request that throws, times out or hits a fatal error after the tunnel started must leave no `ssh` process and no key file behind (Tasks 3, 4). Test: `test_a_failed_connect_through_the_tunnel_leaves_no_process_or_file`.
2. **Values that look like options.** A host `-oProxyCommand=…`, a user `-x`, or a database host `-L…` behind the tunnel → refused at validation and again in `SshCommand` (Tasks 2, 3). Test: `test_values_starting_with_a_dash_are_refused`.
3. **A host name that resolves differently between scan and connect.** The SSH host is resolved once by the policy, and both the scan and the tunnel use that address (Task 5). Test: `test_scan_and_tunnel_use_the_authorised_address`.
4. **An `INT8` id edited and written back.** A `unique_rowid()` key goes to the grid, comes back in an UPDATE and must match exactly one row (Tasks 1, 8). Test: `test_unique_rowid_keys_round_trip_through_an_edit`.
5. **CockroachDB statements the PostgreSQL path assumes.** `pg_cancel_backend`, `VACUUM`, `reltuples` and `pg_total_relation_size` must never be sent to CockroachDB (Tasks 7–10). Each override has its own test.

---

### Task 1: Integers beyond 2⁵³ as text (all engines)

**Files:**
- Modify: `app/Drivers/Pdo/AbstractPdoDriver.php`, `app/Drivers/Pdo/PdoRowExport.php`
- Test: `tests/Unit/Drivers/SafeIntegerTest.php`, a case in `PostgreSqlDriverTest`

**Interfaces:**
- Produces: `AbstractPdoDriver::safeInteger(int $value): int|string`, which returns the int when `abs($value) <= 9007199254740991`, else its decimal text. It is applied to every int leaving `readResult`, the table page reader and `PdoRowExport::exportValue`. SQL files keep writing these values as bare numbers (`exportColumn` numeric).

- [ ] **Step 1: Write the failing tests.**
  - `SafeIntegerTest`: `9007199254740991` stays an int; `9007199254740992` and `-9007199254740993` become text.
  - `PostgreSqlDriverTest::test_bigints_beyond_two_to_the_53_stay_exact`: `SELECT 9007199254740993::int8` gives `'9007199254740993'`. A table page and an export row give the same, and an SQL export writes `9007199254740993` unquoted.
- [ ] **Step 2: Run them.** `php -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit --filter "SafeInteger|bigints_beyond"`. Expected: FAIL (an int comes back).
- [ ] **Step 3: Implement** the method and its three call sites. The grid already shows text in numeric columns right-aligned (SQL Server bigint path).
- [ ] **Step 4: Run** the tests, then Unit + Feature. Expected: PASS.

### Task 2: SSH settings: storage, API, validation and policy

**Files:**
- Create: `database/migrations/2026_12_19_000100_add_ssh_tunnels_to_connection_profiles.php`
- Modify:
  - `app/Models/ConnectionProfile.php` and `app/Data/Database/Connection/SshTunnelConfig.php`
  - `app/Services/Database/ConnectionConfigFactory.php` and `app/Services/Database/ConnectionProfileService.php`
  - `app/Http/Requests/Connections/ConnectionSettingsRequest.php` and `TestConnectionSettingsRequest.php`
  - `app/Http/Presenters/ConnectionProfilePresenter.php`
  - `app/Services/Database/ConnectionPolicy.php` and `config/database-connections.php`
  - `.env.example`
- Test: `tests/Feature/Connections/ConnectionSshSettingsTest.php`, `tests/Unit/Database/ConnectionPolicySshTest.php`

**Interfaces:**
- Produces, columns:
  - plain: `ssh_enabled` (bool, default false), `ssh_host`, `ssh_port` (int, default 22), `ssh_username`, `ssh_auth` (`password`|`key`)
  - encrypted (`EncryptedCredential`, `$hidden`): `ssh_password`, `ssh_private_key`, `ssh_passphrase`
  - host key: `ssh_host_key` (text) and `ssh_host_key_fingerprint` (string)
- Produces, API: a nested `ssh` object with snake_case keys, like the other fields: `enabled`, `host`, `port`, `username`, `auth`, `password`, `private_key`, `passphrase`, `trusted_fingerprint`. Secrets: absent keeps, `null` removes, a string replaces.
- Produces, response: `ssh: {enabled, host, port, username, auth, hasPassword, hasKey, hasPassphrase, hostKey: {algorithm, fingerprint}|null}`.
- Produces: `SshTunnelConfig(host, port, username, ?password, ?privateKey, ?passphrase, ?string $hostKey = null, ?string $resolvedAddress = null)`, with `withResolvedAddress()` and `withHostKey()`. `ConnectionConfig::fingerprint()` covers every field, secrets and host key included.
- Produces: `ConnectionPolicy::authorizeSsh(SshTunnelConfig $ssh, ConnectionConfig $target): array{0: SshTunnelConfig, 1: ConnectionConfig}`.
  - **SSH side.** Checks the SSH host like a database host, resolves it into `resolvedAddress`, and checks the port against `ssh.allowed_ports` (default `[22]` plus `DB_CONNECTIONS_ALLOWED_PORTS`).
  - **Target side.** Checks the target port with the existing port rule. An IP-literal target is checked against `ALWAYS_BLOCKED` and `blocked_cidrs`; a name target is not resolved.
- Config: `database-connections.ssh` = `enabled` (env `DB_CONNECTIONS_SSH_ENABLED`, true), `binary`, `keyscan_binary`, `allowed_ports`, `start_timeout_seconds` (15).

- [ ] **Step 1: Write the failing tests.**
  - **`ConnectionSshSettingsTest`:**
    - store, keep, replace and remove each secret
    - stored columns are not the secret text
    - no response, audit entry or log line contains the password, a key line (`PRIVATE KEY`) or the passphrase
    - `connection.update` lists `ssh_password` etc. as changed fields
    - duplicate copies the settings; delete removes them
    - changing `ssh.host` or `ssh.port` clears `ssh_host_key`
    - SQLite with `ssh.enabled` is a 422
    - a non-key `private_key` is a 422; a key over 16,384 bytes is a 422
    - `test_values_starting_with_a_dash_are_refused` for `ssh.host`, `ssh.username` and the database `host`
    - with `DB_CONNECTIONS_SSH_ENABLED=false`, `ssh.enabled=true` is a 422
  - **`ConnectionPolicySshTest`:**
    - `169.254.169.254` and `0.0.0.0` behind the tunnel are refused
    - `127.0.0.1`, `10.0.0.5` and `db.internal` behind it are allowed
    - a target port outside the allowed list is refused
    - an SSH host in a blocked range is refused
    - an SSH port outside `ssh.allowed_ports` is refused
    - `test_scan_and_tunnel_use_the_authorised_address`: `resolvedAddress` is set from the resolver once
- [ ] **Step 2: Run them.** `php -d extension=zip vendor/bin/phpunit tests/Feature/Connections/ConnectionSshSettingsTest.php tests/Unit/Database/ConnectionPolicySshTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - **Validation.** `ssh.host` follows the host pattern; `ssh.port` is 1–65535; `ssh.username` matches `^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$`. A key must contain `-----BEGIN OPENSSH PRIVATE KEY-----` or `-----BEGIN (RSA |EC )?PRIVATE KEY-----`.
  - **Audit.** Changed field names only.
  - **Feature switch.** The manager still refuses SSH until Task 4.
- [ ] **Step 4: Run** the tests, then Unit + Feature. Expected: PASS.

### Task 3: The tunnel process

**Files:**
- Create:
  - `app/Services/Database/Ssh/SshCommand.php`, `SshTunnel.php`, `SshTunnelFactory.php` and `SshErrorClassifier.php`
  - `app/Exceptions/Database/SshTunnelException.php`
  - `resources/ssh/askpass.php` and `resources/ssh/askpass.cmd`
- Modify: `app/Console/Commands/PruneExports.php`
- Test:
  - `tests/Unit/Ssh/SshCommandTest.php`, `SshErrorClassifierTest.php` and `SshTunnelPruneTest.php`
  - `tests/Integration/Ssh/SshTunnelTest.php` (skips without `DB_IT_SSH_*`)

**Interfaces:**
- Produces: `SshCommand::forTunnel(string $binary, SshTunnelConfig $ssh, string $knownHostsFile, string $emptyFile, ?string $keyFile, int $localPort, string $targetHost, int $targetPort, int $connectTimeout): list<string>`.
  - The argument list is exactly the spec §4 list, with `--` before the host. It throws `InvalidArgumentException` for any value starting with `-`.
  - `BatchMode=yes` only for a key without passphrase; otherwise `BatchMode=no` with `NumberOfPasswordPrompts=1`.
- Produces: `SshTunnel` with `localPort(): int`, `stop(): void` (idempotent, SIGTERM then kill after 2 s) and `__destruct` → `stop()`.
- Produces: `SshTunnelFactory::open(SshTunnelConfig $ssh, string $targetHost, int $targetPort, int $connectTimeout): SshTunnel`, which:
  1. picks a port by binding `127.0.0.1:0`, retrying up to 3 times on a forward failure
  2. writes the key with `TlsFiles` and a temporary `known_hosts`
  3. sets `SSH_ASKPASS` to the helper (the `.cmd` on Windows), `SSH_ASKPASS_REQUIRE=force`, `DISPLAY=none` and `DBSTUDIO_SSH_SECRET=<password or passphrase>`
  4. waits until the local port accepts or `ssh` exits
  5. writes `storage/app/private/ssh/<random>.pid` (pid, start time, command hash)
  6. deletes the key and `known_hosts` files in `finally`
- Produces: `SshTunnelException extends ConnectionFailedException`, with `errorCode()` among the six SSH codes. `SshErrorClassifier::classify(string $stderr): string` maps stderr to a code (spec §4 strings).
- Produces: `SshTunnelFactory::prune(int $olderThanSeconds): int`, called by `exports:prune`. It stops only processes whose command line still matches the recorded hash, with older-than = import timeout + 300 s.
- `askpass.php` prints `getenv('DBSTUDIO_SSH_SECRET')`. It exits 1 if `DBSTUDIO_SSH_ASKED` (a marker file path in the env) already exists, so a second prompt fails at once.

- [ ] **Step 1: Write the failing unit tests.**
  - **`SshCommandTest`:**
    - the exact argument list for password, key and key-with-passphrase
    - no secret anywhere in the list
    - `-F` points at the empty file
    - the dash refusals for host, user and target
  - **`SshErrorClassifierTest`:** each spec string maps to its code, and anything else to `ssh_failed`.
  - **`SshTunnelPruneTest`:** a stale pid file whose process is gone is deleted; a fresh one is kept.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** the classes.
- [ ] **Step 4: Prove askpass on Windows first** (the spec's open point), with `SshTunnelTest::test_password_authentication_works` against the user's OpenSSH Server.
  - **If it passes:** keep it.
  - **If the `.cmd` helper cannot be run by Windows OpenSSH:** record a ledger ruling. Password and passphrase authentication over SSH become Linux-only. `SshTunnelFactory` refuses them on Windows with "Password authentication over SSH is not available on this server: use a key without passphrase.", and the test asserts that refusal instead.
- [ ] **Step 5: Write the integration tests.**
  - `test_key_authentication_works` and `test_a_key_with_a_passphrase_works` (or the refusal above)
  - `test_a_wrong_password_fails_fast`: under 5 s, with `ssh_auth_failed`
  - `test_a_changed_host_key_is_refused`: a wrong pinned key gives `ssh_host_key_changed`
  - `test_forwarding_to_a_closed_port_is_reported`: `ssh_forward_failed`
  - `test_stop_ends_the_process_and_deletes_the_files`
  - `test_no_secret_reaches_the_exception`
  - Each test opens a tunnel to a closed or open local port; the tunnelled databases come in Task 4.
- [ ] **Step 6: Run** `php -d extension=zip vendor/bin/phpunit tests/Unit/Ssh tests/Integration/Ssh`. Expected: PASS (integration skips without settings).

### Task 4: Connections through the tunnel

**Files:**
- Create: `app/Data/Database/Connection/TunnelEndpoint.php`
- Modify:
  - `app/Data/Database/Connection/ConnectionConfig.php` and `app/Services/Database/DatabaseConnectionManager.php`
  - the drivers' `createPdo`: `PostgreSqlDriver.php`, `MySqlDriver.php`, `SqlServerDriver.php`
  - `ConnectionSettingsRequest::sslModes()` (refusals over a tunnel)
- Test: `tests/Integration/Ssh/TunnelledConnectionsTest.php`, `tests/Unit/Database/ConnectionManagerTunnelTest.php` (FakeDriver plus a fake factory)

**Interfaces:**
- Consumes: Task 2 `authorizeSsh`, Task 3 `SshTunnelFactory::open`.
- Produces: `TunnelEndpoint(string $address = '127.0.0.1', int $port)`, and `ConnectionConfig::withTunnel(TunnelEndpoint $endpoint): self`.
  - `connectHost()` returns the tunnel address when a tunnel is set, except for PostgreSQL TLS name checks.
  - The new `connectPort(): ?int` returns the tunnel port, else `effectivePort()`.
  - `tunnel(): ?TunnelEndpoint`.
- Produces, `PostgreSqlDriver::createPdo` with a tunnel: `host=<original host>;hostaddr=<tunnel address>;port=<tunnel port>`, so `verify_full` checks the original name.
- Produces: MySQL/MariaDB and SQL Server refuse `verify_full` with SSH, at validation (422 on `ssl_mode`) and in the driver: "Verifying the server's name is not possible through an SSH tunnel on this engine: choose require or verify_ca."
- Produces, the manager: `prepare()` calls `authorizeSsh`, then opens or reuses a tunnel keyed by `profile id + sha256(SSH settings, host key)`, counted by reference over the entries that use it. `close()` decrements and stops it at zero; `disconnectAll()` stops all. The tunnel is skipped for SQLite.

- [ ] **Step 1: Write the failing tests.**
  - **`ConnectionManagerTunnelTest`:**
    - two databases of one profile share one tunnel
    - closing both stops it
    - a changed host key opens a new one
    - a driver connect failure stops the tunnel: `test_a_failed_connect_through_the_tunnel_leaves_no_process_or_file`, with a fake process
  - **`TunnelledConnectionsTest`** (real `sshd` with PostgreSQL 5432 and MariaDB 3307 behind it, with the existing `DB_IT_PGSQL_*` / `DB_IT_MARIADB_*` credentials and host `127.0.0.1` as seen from the bastion):
    - metadata and a query through the tunnel on both engines
    - a PostgreSQL `verify_full` over the tunnel against the TLS test server (5499) when `DB_IT_TLS_*` is set
    - the `ssh` process is gone after `disconnectAll()`
    - no key file is left in the TLS directory
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Remove the "planned for Phase 8" refusal from `prepare()`. Cancellation needs no change: it opens its own connection.
- [ ] **Step 4: Run** the tests, then Unit + Feature and the PostgreSQL / MariaDB / SQL Server integration suites. Expected: PASS.

### Task 5: Host key trust

**Files:**
- Create: `app/Services/Database/Ssh/SshHostKeyScanner.php`
- Modify:
  - `ConnectionProfileService` (`test`, `testSettings`, `create`, `update`, and a new `forgetHostKey`)
  - `ConnectionProfileController` and `ConnectionSessionController`
  - `routes/api.php`: `DELETE /api/connections/{connection}/ssh-host-key`
  - the presenter, `ConnectionTestResult`
- Test: `tests/Feature/Connections/SshHostKeyTrustTest.php` (with a fake scanner), plus cases in `tests/Integration/Ssh/TunnelledConnectionsTest.php`

**Interfaces:**
- Produces: `SshHostKeyScanner::scan(string $address, int $port, int $timeout): ScannedHostKey`, which runs `ssh-keyscan -T <t> -p <port> -t ed25519,ecdsa,rsa -- <address>` and picks the first of ed25519, ecdsa, rsa.
- Produces: `ScannedHostKey(string $keyLine, string $algorithm, string $fingerprint)`. The fingerprint is `SHA256:` plus base64 without padding of sha256(the decoded key blob).
- Produces, testing an SSH profile with no pinned key and no `ssh.trusted_fingerprint`: a result `{ok: false, code: 'ssh_host_key_unverified', hostKey: {algorithm, fingerprint}}`.
  - **With `ssh.trusted_fingerprint`:** a fresh scan must match, else 422 `ssh_host_key_mismatch` ("The server now shows another key."). A match is used for this test.
  - **On save** of a profile, the server scans again and stores the key and fingerprint.
- Audit: `connection.ssh_host_key_trusted` and `connection.ssh_host_key_forgotten` (connection id and fingerprint).

- [ ] **Step 1: Write the failing tests.**
  - **`SshHostKeyTrustTest`:**
    - an unknown key stops with its fingerprint
    - trusting a matching fingerprint stores it on save
    - a fingerprint the fresh scan does not return is refused
    - the browser can never set `ssh_host_key` directly (field prohibited)
    - forget clears it and is audited
    - another user's profile gives 403 or 404, as the other routes do
    - `test_scan_and_tunnel_use_the_authorised_address`: the scanner gets `resolvedAddress`
  - **Integration:** the full trust flow on the real `sshd`, and a changed key (a second pinned key) refused with the exact message.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests, then Unit + Feature. Expected: PASS.

### Task 6: SSH section of the connection dialog

**Files:**
- Modify: `resources/js/components/dialogs/ConnectionDialog.vue`, `resources/js/types/index.ts`, `resources/js/services/connections.ts` (or the existing API module), `app/Services/Database/EngineCatalog.php` (`ssh: bool` per engine: SSH enabled, the client found, not SQLite)
- Test: `resources/js/components/dialogs/ConnectionDialog.spec.ts`, `tests/Feature/Connections/ConnectionCertificatesTest.php` (catalog assertion)

**Interfaces:**
- Consumes: Task 2 API and Task 5 test results.
- Produces, the section in spec §1 order:
  - the "Use SSH tunnel" switch, Host, Port, User, Authentication
  - secret fields with the 8A pattern ("stored", Replace, Remove)
  - host key status: "Not verified yet: Test the connection to see the server's key" / "Trusted: <ALGORITHM> <fingerprint>" with **Forget key**
  - on `ssh_host_key_unverified`, a panel with the fingerprint and **Trust this key**, which re-runs Test with `ssh.trusted_fingerprint` and keeps it for Save
  - the "SSH tunnels arrive in Phase 8B." note removed
  - secrets cleared from memory on close, as for the password

- [ ] **Step 1: Write the failing component tests.**
  - the section is hidden for SQLite and when the catalog's `ssh` is false
  - payload shapes for keep, replace and remove
  - the trust panel appears on `ssh_host_key_unverified`, and Trust re-sends the fingerprint
  - Forget calls the DELETE route
  - fields are cleared on close
- [ ] **Step 2: Run them.** `npx vitest run resources/js/components/dialogs/ConnectionDialog.spec.ts`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** Vitest and `npx vue-tsc --noEmit`. Expected: PASS. Do not run `prettier --write` on existing files.

### Task 7: CockroachDB connection, statements and cancellation

**Files:**
- Create: `app/Drivers/CockroachDB/CockroachDbDriver.php`, `tests/Integration/Drivers/CockroachDbDriverTest.php`, `scratchpad` script (not in the repo) that starts the throwaway nodes
- Modify:
  - `app/Drivers/PostgreSQL/PostgreSqlDriver.php`: the private methods the subclass overrides become `protected`, with no behaviour change
  - `config/database-drivers.php`, `app/Enums/DatabaseType.php` (TLS modes disable, prefer, require, verify_ca, verify_full, and TLS files), `app/Services/Database/EngineCatalog.php`
  - `.env.example`
- Test: `CockroachDbDriverTest extends NetworkDriverIntegrationTestCase` (base contract plus `TlsIntegration`), `PostgreSqlDriverTest::test_a_cockroachdb_server_is_refused_as_postgresql`

**Interfaces:**
- Produces: `CockroachDbDriver extends PostgreSqlDriver`, registered for `DatabaseType::CockroachDB`, with:
  - **`afterConnect`:** reads `SHOW crdb_version`, refuses before 24.1 ("CockroachDB 24.1 or later is required; this server is <version>."), and reads `SHOW session_id`.
  - **`capabilities()`:** the PostgreSQL list without `TransactionalDdl`. `QueryCancellation` only when the login may cancel; `StoredProcedures` always; `Explain`.
  - **`sessionId(): ?string`:** returns `crdb:<session_id>`.
  - **`cancelSession(string)`:** validates `^crdb:[0-9a-f]{32}$`, reads `query_id` from `[SHOW CLUSTER QUERIES] WHERE session_id = ?`, then runs `CANCEL QUERY` with the id bound.
- Produces: `PostgreSqlDriver::afterConnect` refuses a `version()` containing `CockroachDB` with the exact message in Global Constraints.

- [ ] **Step 1: Start the nodes.** An insecure node on 26257 and a secure node (`cockroach cert create-ca/create-node/create-client`) on 26258, both in the scratchpad. Write `DB_IT_COCKROACH_*` to `.env.testing` with a script that prints no value; the test user exists only on the throwaway node.
- [ ] **Step 2: Write the failing tests.**
  - the base contract: connect, auth failure, databases and schemas, query, pagination, errors, cancellation from another connection (the base test)
  - TLS modes on the secure node
  - `test_versions_before_24_1_are_refused` (unit level, with a stubbed version)
  - the PostgreSQL refusal
- [ ] **Step 3: Run them.** `php -d extension=pdo_pgsql -d extension=zip vendor/bin/phpunit --testsuite Integration --filter "CockroachDbDriverTest|cockroachdb_server_is_refused"`. Expected: FAIL (driver missing).
- [ ] **Step 4: Implement.** Retries: 40001 errors are shown as the server's message plus its hint (no client retry).
- [ ] **Step 5: Run** the tests, then `PostgreSqlDriverTest` in full. Expected: PASS, and PostgreSQL is unchanged.

### Task 8: Introspection, values and record editing

**Files:**
- Modify: `app/Drivers/CockroachDB/CockroachDbDriver.php`
- Test: cases in `CockroachDbDriverTest`

**Interfaces:**
- Produces, overrides of the PostgreSQL catalog methods that probes show differ:
  - **Row estimates.** From `crdb_internal.table_row_statistics` (null when absent), never `reltuples`.
  - **No size.**
  - **System schemas.** `crdb_internal` and `pg_extension` added to the system list.
  - **Hidden columns.** `ColumnInfo` marks `rowid` hidden (from `information_schema.columns.is_hidden`), and the data grid leaves hidden columns out.
- Produces, editing a table without a primary key: the record-editing key uses `rowid` (`RecordEditorInterface` key discovery), and edits and deletes match one row.

- [ ] **Step 1: Write the failing tests.**
  - metadata of tables, views, indexes, foreign keys and routines through the base contract
  - `test_row_estimates_do_not_use_reltuples`
  - `test_hidden_rowid_is_not_a_grid_column_but_keys_tables_without_a_primary_key`
  - `test_unique_rowid_keys_round_trip_through_an_edit` (Review Focus 4)
  - the record-editing contract
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement**, each override proven by its test.
- [ ] **Step 4: Run** `CockroachDbDriverTest` and `PostgreSqlDriverTest`. Expected: PASS.

### Task 9: Table designer

**Files:**
- Modify: `app/Drivers/CockroachDB/CockroachDbDriver.php`, a `CockroachDbSchemaGenerator extends PostgreSqlSchemaGenerator` if the overrides need one
- Test: `tests/Unit/Database/Schema/CockroachDbSchemaGeneratorTest.php`, schema-editing cases in `CockroachDbDriverTest`

**Interfaces:**
- Produces: plans that run statement by statement. The driver does not report `TransactionalDdl`, so the existing 6A non-transactional path and warning apply.
  - A primary key change is `ALTER TABLE … ALTER PRIMARY KEY USING COLUMNS (…)`.
  - A plan with a type change and any other change is refused with "Apply the type change on its own".
  - Identity added to an existing column is locked with a reason.

- [ ] **Step 1: Write the failing tests.**
  - generator SQL for add, rename and drop column, defaults, indexes, foreign keys, comments, and a primary key change
  - the type-change refusal
  - the schema-editing contract on the node, including a type change applied alone
  - `test_a_failed_plan_keeps_the_statements_before_it`, which shows the warning is true
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests and the PostgreSQL generator tests. Expected: PASS.

### Task 10: Views, routines, triggers and maintenance

**Files:**
- Modify: `app/Drivers/CockroachDB/CockroachDbDriver.php`
- Test: `ObjectEditingIntegration` and `RoutineRunIntegration` used by `CockroachDbDriverTest`, plus its own cases

**Interfaces:**
- Produces: object saves run in a transaction that starts with `SET LOCAL autocommit_before_ddl = off`.
- Produces: `objectEditorInfo()`:
  - kinds: view, materialized_view, function, procedure, trigger
  - rename only for the kinds a test proves
  - `triggerToggle` true
  - maintenance `['analyze']`
- Produces: `planMaintenance` refuses vacuum and optimize.

- [ ] **Step 1: Write the failing tests.**
  - the shared object-editing and routine-run contracts
  - `test_a_failed_save_keeps_the_old_object`, for each kind; a kind that cannot pass is saved as non-atomic with the warning, and a ledger ruling is recorded
  - a disabled trigger stays disabled after a save
  - `test_vacuum_is_not_offered`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests. Expected: PASS.

### Task 11: Export and import

**Files:**
- Modify: `app/Drivers/CockroachDB/CockroachDbDriver.php`, `tests/Integration/Drivers/RowImportIntegration.php` (engine branches where needed)
- Test: `RowExportIntegration`, `SqlExportIntegration` and `RowImportIntegration` used by `CockroachDbDriverTest`

**Interfaces:**
- Produces: `openSnapshot` with `BEGIN TRANSACTION AS OF SYSTEM TIME '-1us'`. If a test shows it restarts or is inconsistent, use `BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY` and record a ruling.
- Produces: SQL files whose `CREATE TABLE` keeps `unique_rowid()` and CockroachDB types.
- Produces: a 40001 error during an import fails it with "CockroachDB asked to retry the import's transaction, so no row was kept: <message>".

- [ ] **Step 1: Write the failing tests.**
  - the shared export, SQL-export and import contracts
  - `test_the_export_sees_one_moment` (shared)
  - `test_unique_rowid_defaults_survive_an_sql_round_trip`
  - `test_a_retry_error_fails_the_import_and_keeps_nothing`, forced with `crdb_internal.force_retry`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests. Expected: PASS.

### Task 12: Round trips, docs, checks, browser and review

**Files:**
- Modify:
  - `tests/Integration/Imports/RoundTripIntegrationTest.php`: `test_cockroachdb`, every format, the SQL export restored into a second database, and 300,000 rows with memory growth under 32 MB
  - `resources/js/components/workspace/tabs/WelcomeTab.vue`: Phase 8 detail "8A, 8B done; next: Oracle (8C)"
  - `README.md`, `app/Drivers/README.md`, `.env.example`
- Create: `docs/phase-8b-cockroachdb-ssh.md`

- [ ] **Step 1:** Add the round trip. Run it. Expected: PASS.
- [ ] **Step 2: Docs.**
  - the OpenSSH Server and test account setup (exact PowerShell lines), and the test key generation
  - the CockroachDB nodes
  - SSH settings and host key trust
  - `DB_CONNECTIONS_SSH_*`
  - TLS over a tunnel per engine
  - every limit in the spec's "Known limits"
- [ ] **Step 3: Run every check.**
  - `npm run build`, Unit + Feature, Larastan, Pint (project paths), Vitest, vue-tsc
  - Integration in the background to the scratchpad, with `-d extension=pdo_sqlsrv_82_ts_x64` and `--display-skipped`

  Expected: no failures; skips only the known engine-not-applicable ones and those whose settings are missing.
- [ ] **Step 4: Browser** on port 8001 with the worker:
  - a CockroachDB connection: explorer, query with a cancel, an edit of a `unique_rowid()` row, a designer change, a function, export and import
  - a PostgreSQL connection through SSH: the trust step, then explore

  The user signs in.
- [ ] **Step 5: Final review** with the executing skill's procedure, then one fix pass.
