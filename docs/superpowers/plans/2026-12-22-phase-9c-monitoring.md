# Phase 9C Server Monitor Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Server Monitor tab per connection: live sessions with Stop Query and Kill Session, server status and variables, and DB Studio's pending jobs on that connection.

**Architecture:** Each network driver implements an optional `ServerMonitorInterface` through a trait beside the driver, as with `MySqlRowExport`. `ServerMonitorService` adds everything engine-neutral: masking, limits, the right-target checks and audit. A thin controller serves the Vue tab, which polls one section at a time.

**Tech Stack:** Laravel 12, PHP 8.2, PDO, PHPUnit 11, Larastan, Pint; Vue 3, TypeScript, Pinia, Vitest. No new dependency.

**Spec:** `docs/superpowers/specs/2026-12-22-phase-9c-monitoring-design.md`

## Global Constraints

- **No code commits unless the user asks.** Tasks end with green tests, not a commit.
- Refresh every 5 s, one read at a time, timed from the end of the last. Pause after 10 minutes without mouse or keyboard action.
- At most 1,000 sessions and 10,000 characters of each query. Reads time out after 10 s. 120 requests a minute per user.
- Permissions: `server.monitor` "Monitor servers", `server.kill` "Stop queries and sessions". Defaults: Super Administrator, Administrator, Database Administrator.
- Query text is never audited, and never leaves the service unmasked.
- Tests create or drop only `dbstudio_it_*` databases, and **stop or kill only sessions the test itself opened**. Create no database accounts. The MySQL server on 3306 holds the user's real databases.
- Never print values from `.env` or `.env.testing`. Do not change php.ini; load extensions per process.
- Pint on named files only. Never run `prettier --write` on existing files. Run Vitest, type-check and build from the repo root.
- `PHPT` below means `php -d extension=pdo_pgsql -d extension=zip -d extension=pdo_sqlsrv_82_ts_x64 vendor/bin/phpunit`.

## Review Focus

1. **A login with few privileges:** the list shows what the server allows, with a notice naming the missing privilege; unreadable figures are null, never a failed page. `test_a_part_the_login_may_not_read_is_null_with_a_notice` (Task 3), `test_hidden_queries_are_null_with_a_notice` (Task 4).
2. **Query text cut by the server inside a password:** nothing of the password is sent. `test_a_password_cut_off_by_the_server_is_masked` (Task 2).
3. **The session ended between the list and the click:** "This session has already ended.", and nothing else is hit. `test_a_session_that_ended_is_reported_and_nothing_is_killed` (Task 2).
4. **The server goes away while the monitor is open:** polling stops, the rows stay and are marked old, and Refresh starts it again. Vitest `stops after an error and keeps the last rows` (Task 7).
5. **The server restarts between two reads,** so its counter goes back: the rate shows "–", never a negative number. Vitest `shows no rate when the counter went back` (Task 7).

---

### Task 1: Permissions

**Files:**
- Create: `database/migrations/2026_12_24_000100_add_server_monitor_permissions.php`
- Modify: `app/Enums/Permission.php`, `app/Enums/Role.php`, `app/Services/Access/ConnectionAccess.php` (class comment only), `resources/js/types/index.ts` (permission union)
- Test: `tests/Feature/Access/ServerMonitorPermissionsTest.php`

**Interfaces:**
- Produces: `Permission::MonitorServers = 'server.monitor'`, `Permission::KillSessions = 'server.kill'`, added at the end of the enum.

- [ ] **Step 1: Write the failing tests.**
  - `test_administrators_and_dbas_have_both_by_default`; Developer and Read-Only have neither.
  - `test_the_migration_adds_them_to_an_edited_map_and_changes_nothing_else`: remove both permissions and also `database.backup` from `dba`, run the migration's `up()`; `dba` has the two new ones and still no `database.backup`; `developer` is unchanged; running `up()` twice does not fail.
  - `test_the_migration_clears_the_cached_map`: warm `RolePermissions`, run `up()`, a fresh instance sees the new permissions.
  - `test_a_write_share_keeps_them_and_a_read_share_does_not`, through `ConnectionAccess::permissions()` for a DBA.
- [ ] **Step 2: Run** `PHPT tests/Feature/Access tests/Unit/RoleTest.php`. Expected: FAIL (undefined enum case).
- [ ] **Step 3: Implement.** The migration uses `insertOrIgnore` for the roles `admin` and `dba` with literal strings, then forgets `RolePermissions::CACHE_KEY` as the 9A migration does. `down()` deletes the two permissions. `OWNER_ONLY` and `READ_SHARE` stay as they are: that already gives the write/read rule.
- [ ] **Step 4: Run** the same command plus `tests/Feature/Admin tests/Unit/Access tests/Feature/AuthorizationTest.php`. Expected: PASS.

### Task 2: Contract, masking and service

**Files:**
- Create: `app/Contracts/Database/ServerMonitorInterface.php`; in `app/Data/Database/Monitor/`: `ServerSession.php`, `SessionList.php`, `ServerStatus.php`, `ServerValue.php`, `VariableList.php`; `app/Support/Sql/MonitorMask.php`; `app/Services/Database/ServerMonitorService.php`; `app/Exceptions/Database/MonitorActionRejectedException.php`
- Modify: `app/Enums/DriverFeature.php` (`ServerMonitoring = 'server_monitoring'`), `bootstrap/app.php` (status 409 for the four codes below), `tests/Fixtures/Drivers/FakeDriver.php` (implements the interface from static state: `$sessions`, `$status`, `$variables`, `$stopped`, `$killed`)
- Test: `tests/Unit/Support/MonitorMaskTest.php`, `tests/Feature/Database/ServerMonitorServiceTest.php`

**Interfaces:**
- Produces:

```php
interface ServerMonitorInterface
{
    public function serverSessions(): SessionList;      // query text unmasked, cut to 10,000 characters
    public function serverStatus(): ServerStatus;
    public function serverVariables(): VariableList;
    public function stopQueryUnavailable(): ?string;    // why Stop Query is not offered
    public function stopQuery(string $sessionId): bool; // false: the session or query is gone
    public function killSession(string $sessionId): bool;
}

ServerSession(string $id, string $number, ?string $user, ?string $host, ?string $database, ?string $program,
    string $state, bool $active, ?int $seconds, list<string> $blockedBy /* numbers */, ?string $query, bool $system, bool $own)
SessionList(list<ServerSession> $sessions, ?string $notice = null)
ServerStatus(?string $version, ?int $uptimeSeconds, ?int $connections, ?int $maxConnections,
    ?float $counter, string $counterLabel /* "queries/s" … */, list<ServerValue> $values, ?string $notice = null)
ServerValue(string $name, ?string $value)
VariableList(list<ServerValue> $variables, ?string $notice = null)
```

  - `id` is what `stopQuery`/`killSession` take (it carries the start time where ids are reused); `number` is what people see.
  - `MonitorMask::query(string $sql): string`, `MonitorMask::variable(string $name, ?string $value): ?string`
  - `ServerMonitorService::sessions(User, ConnectionProfile): array{sessions: list<array{session: ServerSession, fingerprint: string}>, truncated: bool, notice: ?string, stopUnavailable: ?string}`
  - `status(User, ConnectionProfile): ServerStatus`, `variables(User, ConnectionProfile): VariableList`
  - `stopQuery(User, ConnectionProfile, string $id, string $fingerprint): void`, `kill(User, ConnectionProfile, string $id): void`
  - `MonitorActionRejectedException(string $message, string $reason)`; codes and messages:
    - `session_gone`: "This session has already ended."
    - `query_changed`: "This session now runs another query. Nothing was stopped."
    - `nothing_running`: "This session runs no query now."
    - `session_protected`: "This session belongs to the server or to this monitor and cannot be stopped."

- [ ] **Step 1: Write `MonitorMaskTest`.**
  - `test_a_password_cut_off_by_the_server_is_masked`: `ALTER ROLE bob PASSWORD 'hunt` → `ALTER ROLE bob PASSWORD ********`.
  - `test_account_statements_of_every_engine_are_masked` (data provider): `CREATE USER a IDENTIFIED BY 'x'`, `CREATE USER a IDENTIFIED BY plainpw`, `CREATE LOGIN a WITH PASSWORD = 'x', CHECK_POLICY = OFF`, `CREATE DATABASE SCOPED CREDENTIAL c WITH IDENTITY = 'i', SECRET = 'x'`, `/* c */ SET PASSWORD FOR a = PASSWORD('x')`: the result never contains the secret and still starts like the statement.
  - `test_ordinary_queries_are_unchanged`: `SELECT password FROM users WHERE id = 1`, `UPDATE t SET secret = 1`.
  - `test_secret_variables_are_masked`: `primary_conninfo`, `ssl_passphrase_command`, `archive_command`, `wsrep_sst_auth`, `some.api_key`, `x_token` → `********`; `max_connections`, `password_encryption`, `key_buffer_size`, `innodb_ft_min_token_size`, `keyring_operations` keep their value; an empty or null secret stays as it is.
- [ ] **Step 2: Write `ServerMonitorServiceTest`** with FakeDriver:
  - `test_the_profile_must_be_connected` (`NotConnectedException`).
  - `test_an_engine_without_monitoring_is_refused` (`UnsupportedFeatureException`).
  - `test_sessions_are_masked_sorted_and_capped`: 1,001 sessions → 1,000 and `truncated`; active first, then longest-running first.
  - `test_stop_sends_the_session_id_to_the_driver_and_is_audited`: `server.query_stopped` with `connection_id`, `session`, `session_user`, `database`, `accepted`; no audit value contains the query text.
  - `test_kill_is_audited`: `server.session_killed`, same fields.
  - `test_stop_is_refused_when_the_query_changed`; `test_stop_is_refused_for_an_idle_session`.
  - `test_a_session_that_ended_is_reported_and_nothing_is_killed`: unknown id, and a driver that answers false; both `session_gone`.
  - `test_system_sessions_and_the_monitors_own_are_protected`, for stop and kill.
  - `test_the_fingerprint_does_not_reveal_the_query`: it differs from `hash('sha256', $query)`.
- [ ] **Step 3: Run** `PHPT tests/Unit/Support/MonitorMaskTest.php tests/Feature/Database/ServerMonitorServiceTest.php`. Expected: FAIL (classes missing).
- [ ] **Step 4: Implement.**
  - `MonitorMask::query`: `SqlSecretRedactor::redact()` first. Then, if the statement's first word after comments is `CREATE`, `ALTER`, `SET`, `GRANT`, `CHANGE`, `OPEN`, `BACKUP` or `RESTORE`, cut the text after the first whole word `PASSWORD`, `IDENTIFIED`, `SECRET` or `CREDENTIAL` that is followed by more text, and append `********`. The rest of such a statement (for example the columns after a column named `password`) is lost too; that is accepted and documented.
  - `MonitorMask::variable`: mask when the name matches `/passw(or)?d$|secret|token$|credential|conninfo|passphrase|_command$|(^|[._])(api|private|encryption)_?key$|sst_auth$/i`.
  - Fingerprint: `hash_hmac('sha256', $session->query ?? '', app key)`, taken from the unmasked text.
  - The service resolves the driver as `DatabaseMetadataService::driver()` does, without a database. Stop and kill read `serverSessions()` again and look the id up there before acting.
- [ ] **Step 5: Run** the same command. Expected: PASS.

### Task 3: MySQL and MariaDB

**Files:**
- Create: `app/Drivers/MySQL/MySqlServerMonitor.php` (trait)
- Modify: `app/Drivers/MySQL/MySqlDriver.php` (trait, interface, feature)
- Test: `tests/Unit/Drivers/MySqlServerMonitorTest.php`, `tests/Integration/Drivers/ServerMonitorIntegration.php` (trait used by the MySQL-family, PostgreSQL, CockroachDB and SQL Server driver tests)

**Interfaces:**
- Consumes: Task 2's interface and data classes.
- Produces: the shared integration trait, whose victim is a child PHP process (the existing `tests/Fixtures/Drivers/cancellation-child.php`), never another session.

- [ ] **Step 1: Write the integration trait's tests.**
  - `test_monitor_lists_this_session_as_its_own`: exactly one session has `own`, and its `id` equals `sessionId()`.
  - `test_monitor_shows_and_stops_a_running_query`: the child runs `cancellableSlowStatement()`; its row is active with that text; `stopQuery()` is true; the child's output starts with `error:` within 3 s, as in the existing cancellation test. Skipped when `stopQueryUnavailable()` is not null.
  - `test_monitor_kills_a_session`: after `killSession()` the child's id is gone from the list.
  - `test_monitor_reads_status_and_variables`: version, uptime and connections are not null, the counter does not fall between two reads, variables are not empty.
  - `test_an_unknown_session_is_not_stopped`: a well-formed id that does not exist gives false; an id with SQL in it throws `QueryExecutionException`.
- [ ] **Step 2: Write the unit test** `test_a_part_the_login_may_not_read_is_null_with_a_notice`, with the driver's `executeQuery` replaced in a test subclass: no `PROCESS` privilege → a notice containing `PROCESS`; a refused lock-wait read → empty `blockedBy` and no exception. Also `test_server_threads_are_system_sessions` for `system user`, `event_scheduler` and `Binlog Dump`.
- [ ] **Step 3: Run** `PHPT tests/Unit/Drivers/MySqlServerMonitorTest.php tests/Integration/Drivers/MariaDbDriverTest.php --filter "monitor|unknown_session|login|threads"`. Expected: FAIL.
- [ ] **Step 4: Implement.** All reads go through `$this->executeQuery()` with a 10 s timeout.
  - Sessions: `SHOW FULL PROCESSLIST`. Active when Command is not `Sleep` or `Daemon`. `KILL QUERY` through `cancelSession()`; `KILL CONNECTION <digits>`, where error 1094 gives false.
  - Lock waits: `information_schema.INNODB_LOCK_WAITS` with `INNODB_TRX` on MariaDB and MySQL 5.7, `performance_schema.data_lock_waits` with `INNODB_TRX` on MySQL 8.
  - The `PROCESS` check reads `information_schema.USER_PRIVILEGES`. Notice: "This login may see only its own sessions. It needs the PROCESS privilege to see all of them."
  - Status: `SHOW GLOBAL STATUS` (`Uptime`, `Threads_connected`, `Questions`) and `@@max_connections`; label `queries/s`. Variables: `SHOW GLOBAL VARIABLES`.
- [ ] **Step 5: Run** the same command. Expected: PASS.

### Task 4: PostgreSQL

**Files:**
- Create: `app/Drivers/PostgreSQL/PostgreSqlServerMonitor.php` (trait)
- Modify: `app/Drivers/PostgreSQL/PostgreSqlDriver.php`
- Test: `tests/Unit/Drivers/PostgreSqlServerMonitorTest.php`, `tests/Integration/Drivers/PostgreSqlDriverTest.php` (uses Task 3's trait)

- [ ] **Step 1: Write the failing tests.** Unit: `test_hidden_queries_are_null_with_a_notice` (`<insufficient privilege>` → null query, notice naming `pg_read_all_stats`), `test_background_processes_are_system_sessions`. Integration, beside the shared trait: `test_monitor_names_the_blocking_session`: two child or driver sessions of the test lock one row of a fixture table; the waiter's `blockedBy` holds the holder's number.
- [ ] **Step 2: Run** `PHPT tests/Unit/Drivers/PostgreSqlServerMonitorTest.php tests/Integration/Drivers/PostgreSqlDriverTest.php --filter "monitor|unknown_session|hidden|background"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Sessions from `pg_stat_activity`: id `pid:backend start` exactly as `sessionId()`; `left(query, 10000)`; seconds from `query_start` when active, else from `state_change`; `pg_blocking_pids(pid)`; system when `backend_type <> 'client backend'` (PostgreSQL 10 or later). An idle session's `query` is its last one: send it, with `active` false.
  - `killSession`: `pg_terminate_backend`, matching pid and start time as `cancelSession()` does.
  - Status: `pg_postmaster_start_time()`, session count, `max_connections`, the sum of `xact_commit + xact_rollback` over `pg_stat_database`; label `transactions/s`; values are the summed `pg_stat_database` columns. Variables: `pg_settings`, with the unit appended.
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 5: SQL Server, CockroachDB, Oracle, and SQLite's reason

**Files:**
- Create: `app/Drivers/SQLServer/SqlServerServerMonitor.php`, `app/Drivers/CockroachDB/CockroachDbServerMonitor.php`, `app/Drivers/Oracle/OracleServerMonitor.php` (traits)
- Modify: the three drivers, `app/Enums/DatabaseType.php` (`monitorUnavailableReason(): ?string`), `app/Services/Database/EngineCatalog.php` (key `monitor: {available: bool, reason: string|null}`), `resources/js/types/index.ts` (`DatabaseEngine.monitor?`)
- Test: `tests/Unit/Drivers/OtherServerMonitorsTest.php`, `tests/Feature/Database/EngineCatalogMonitorTest.php`; the shared trait in `SqlServerDriverTest` and `CockroachDbDriverTest`

- [ ] **Step 1: Write the failing tests.**
  - `test_sql_server_offers_no_stop_query`: reason "SQL Server cannot stop one query. Kill the session instead.", and `stopQuery()` throws `UnsupportedFeatureException` without sending `KILL`.
  - `test_sql_server_kill_matches_the_login_time`; `test_sql_server_without_view_server_state_has_a_notice`.
  - `test_cockroachdb_cancels_the_session_by_its_id`: a bound `CANCEL SESSION IF EXISTS`.
  - `test_oracle_kills_with_sid_and_serial`: `ALTER SYSTEM KILL SESSION '12,345' IMMEDIATE`; ORA-00030 gives false; `test_oracle_without_cancel_gives_the_reason`: "Stop Query needs Oracle 18c or later and the ALTER SYSTEM privilege."
  - `test_oracle_without_v_session_has_a_clear_error`: message "This login may not read V$SESSION. It needs the SELECT_CATALOG_ROLE role."
  - `EngineCatalogMonitorTest`: SQLite is unavailable with "SQLite has no server to monitor."; every other engine is available.
- [ ] **Step 2: Run** `PHPT tests/Unit/Drivers/OtherServerMonitorsTest.php tests/Feature/Database/EngineCatalogMonitorTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - **SQL Server:** `sys.dm_exec_sessions` left-joined to requests and `sys.dm_exec_sql_text`; id `spid:login time` as `sessionId()`; system when `is_user_process = 0`; counter `Batch Requests/sec`, label `batches/s`; variables from `sys.configurations`; privilege check `HAS_PERMS_BY_NAME(NULL, NULL, 'VIEW SERVER STATE')`.
  - **CockroachDB** overrides every method of the PostgreSQL trait: `[SHOW CLUSTER SESSIONS]`, id `crdb:<32 hex>`; status from `crdb_internal.node_metrics` (`sys.uptime`, `sql.conns`, `sql.query.count`), label `queries/s`; variables from `[SHOW CLUSTER SETTINGS]`. A refused read gives nulls and a notice.
  - **Oracle:** `v$session` with `v$sql`, id `sid,serial#`; own by `SYS_CONTEXT('USERENV','SID')`; system when `type = 'BACKGROUND'`; `v$instance`, `v$sysstat` (`execute count`, label `executions/s`), `v$parameter`.
- [ ] **Step 4: Run** the same command. Expected: PASS. Then run `SqlServerDriverTest` and `CockroachDbDriverTest` with `--filter monitor` if their servers answer, and note in the ledger whether they did.

### Task 6: API and background jobs

**Files:**
- Create: `app/Http/Controllers/Api/ServerMonitorController.php`, `app/Http/Presenters/ServerMonitorPresenter.php`, `app/Http/Requests/Monitor/StopQueryRequest.php`, `app/Http/Requests/Monitor/KillSessionRequest.php`, `app/Services/Database/ConnectionJobs.php`
- Modify: `routes/api.php`, `bootstrap/app.php` (rate limiter `server-monitor`, 120 a minute)
- Test: `tests/Feature/Database/ServerMonitorApiTest.php`

**Interfaces:**
- Consumes: Task 2's service.
- Produces, under `/api/connections/{connection}/monitor`:
  - `GET processes` → `data: {sessions: [{id, number, user, host, database, program, state, active, seconds, blockedBy, query, system, own, fingerprint}], truncated, notice, stopUnavailable, canKill}`
  - `GET status` → `data: {version, uptimeSeconds, connections, maxConnections, counter, counterLabel, values: [{name, value}], notice, readAt}` (`readAt` in ms)
  - `GET variables` → `data: {variables: [{name, value}], notice}`
  - `GET jobs` → `data: {jobs: [{kind: 'export'|'import'|'backup'|'restore', id, name, user, status, progress, startedAt}], worker}`
  - `POST processes/stop` `{id, fingerprint}` and `POST processes/kill` `{id}` → 204
  - `ConnectionJobs::pending(ConnectionProfile): list<array>`; `progress` is a short text such as "1,200 rows" or "12 MB".

- [ ] **Step 1: Write the failing tests.**
  - `test_reads_need_server_monitor` and `test_actions_need_server_kill_and_server_monitor` (403); another user's connection is 404; a read share is 403; a write share of a DBA is 200.
  - `test_processes_have_the_documented_shape`; `canKill` is false without `server.kill`.
  - `test_no_response_contains_a_secret`: a fake session running `ALTER ROLE bob PASSWORD 'hunter2'` and a variable `primary_conninfo` with `hunter2`.
  - `test_a_rejected_stop_is_409_with_its_message` for `query_changed`.
  - `test_ids_are_limited`: an id over 64 characters or with characters outside `[A-Za-z0-9:,]` is 422.
  - `test_jobs_lists_every_users_pending_jobs_of_this_connection_only`: a finished job, another connection's job and a safety backup of a running restore; the first two are absent, the third is present. The response holds no file path.
- [ ] **Step 2: Run** `PHPT tests/Feature/Database/ServerMonitorApiTest.php`. Expected: FAIL (404 routes).
- [ ] **Step 3: Implement.** Authorize as `QueryController::authorize()` does, with the `use` policy plus the permissions. Restores belong to their target connection.
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 7: Polling and the tab

**Files:**
- Create: `resources/js/types/monitor.ts`, `resources/js/services/monitor.ts`, `resources/js/composables/useMonitorPolling.ts`, `resources/js/utils/monitor.ts`, `resources/js/components/workspace/tabs/MonitorTab.vue`, `resources/js/components/monitor/ProcessList.vue`, `resources/js/components/monitor/ValueList.vue`, `resources/js/components/monitor/JobList.vue`, `resources/js/components/monitor/StopDialog.vue`
- Modify: `resources/js/types/workspace.ts` (kind `monitor`), `resources/js/components/workspace/tabRegistry.ts` (icon `Activity`), `resources/js/stores/workspace.ts` (title "Server Monitor"), `resources/js/utils/routes.ts`
- Test: `useMonitorPolling.spec.ts`, `utils/monitor.spec.ts`, `MonitorTab.spec.ts`, each beside its source

**Interfaces:**
- Consumes: Task 6's API.
- Produces:
  - `useMonitorPolling(read: () => Promise<void>, active: Ref<boolean>): { paused: Ref<'user' | 'idle' | 'error' | null>; reading: Ref<boolean>; updatedAt: Ref<Date | null>; error: Ref<string | null>; pause(): void; refresh(): Promise<void> }`; `refresh()` also ends any pause.
  - `rate(previous: {counter, readAt} | null, current): number | null`, `duration(seconds: number | null): string` ("00:42", "1:02:03", "2 d 03:00")
  - Tab params `{ connectionId }`, key `monitor:<connectionId>`, title `Monitor: <name>`.

- [ ] **Step 1: Write the failing specs** with fake timers.
  - Polling: `reads again 5 s after the last read ended`; `never reads twice at once`; `does not read while the tab or the page is hidden`; `pauses after 10 minutes without activity and says so`; `stops after an error and keeps the last rows`.
  - Utils: `shows no rate when the counter went back`; no rate on the first read; `duration` for each form above and null → "–".
  - Tab: `offers Connect when the connection is closed` and reads nothing; `reads only the section on screen`; `Variables is read once, and again on Refresh`; `shows the whole query of the selected row`; `Hide idle and the search filter the rows`; `Stop and Kill are disabled for system and own sessions, and without server.kill`; `Stop Query is disabled with the engine's reason`; `the dialog names the session and says what happens`, with the spec's two sentences; `sends the fingerprint and reads the list again`; `a refused stop shows the server's message`; `keeps the selection across refreshes, and drops it when the session ended`; `an open dialog keeps the query it was opened for`.
- [ ] **Step 2: Run** `npx vitest run useMonitorPolling monitor MonitorTab`. Expected: FAIL.
- [ ] **Step 3: Implement**, with the table markup and buttons of `BackupsTab.vue`. Values are rendered as text only (no `v-html`).
- [ ] **Step 4: Run** the same command and `npm run -s type-check`. Expected: PASS, exit 0.

### Task 8: Menus

**Files:**
- Modify: `resources/js/components/explorer/ExplorerPanel.vue` (`connectionMenu`, after Test Connection), `resources/js/composables/useAppCommands.ts` and the Tools menu that lists its commands
- Test: `resources/js/composables/useAppCommands.spec.ts`, `resources/js/utils/monitor.spec.ts`

**Interfaces:**
- Produces: `monitorHint(profile, engines, permissions): string | undefined` in `utils/monitor.ts`: 'Requires the “Monitor servers” permission', the engine's reason, or undefined.

- [ ] **Step 1: Write the failing specs:** `monitorHint` for each case; the Tools command opens the selected connection's tab, and without a selection says "Select a connection in the explorer first"; opening twice focuses the same tab.
- [ ] **Step 2: Run** `npx vitest run useAppCommands monitor`. Expected: FAIL.
- [ ] **Step 3: Implement** the item "Server Monitor…" in both menus.
- [ ] **Step 4: Run** the same command. Expected: PASS.

### Task 9: Documentation and full verification

**Files:**
- Create: `docs/phase-9c-monitoring.md`
- Modify: `README.md` (status line and a 9C bullet)

- [ ] **Step 1: Write the documentation:** what each engine shows and the privilege it needs, permissions and shares, refreshing and the pauses, masking, audit entries, and limits (the short gap in Stop Query, MySQL roles and the `PROCESS` check, managed servers that refuse `KILL`, Oracle not verified, one Oracle RAC instance only).
- [ ] **Step 2: Run the checks.** Pint on the changed files: `passed`. Larastan (`php -d memory_limit=2G … vendor/bin/phpstan analyse --no-progress --error-format=raw`): 0 errors. `PHPT --testsuite Unit,Feature`, `npx vitest run`, `npm run -s type-check`, `npm run -s build`: all pass.
- [ ] **Step 3: Run the Integration suite.** Expected: failures only in tests whose servers are not running; list them.
- [ ] **Step 4: Browser check** on MariaDB and PostgreSQL, after copying the dev database file and migrating: open the monitor, watch it refresh and pause, stop and kill a `SELECT SLEEP`/`pg_sleep` session started by a script of this check, read the audit entries, and confirm that no request is sent while the tab is hidden. Remove what the check created and stop only the servers it started.
