# Phase 9C: server monitor

The server monitor shows what runs on a connection's database server now, including the sessions of other programs. It can stop a query or end a session. It also shows DB Studio's own background jobs on that connection. Nothing is sampled or stored: the server is only read while a monitor tab is on screen.

Open it from the explorer (right-click a connection → **Server Monitor…**) or from the Tools menu. Each connection has one tab. A closed connection can be opened from the tab.

## Sections

- **Processes**: every session the login may see, running ones first, the longest-running on top. Selecting a session shows its whole query. "Hide idle" keeps idle sessions that block another one.
- **Status**: the server's status values. The header line shows the version, uptime, connections and the rate of queries.
- **Variables**: the server's settings, read once and again on Refresh.
- **Background jobs**: queued and running exports, imports, backups and restores of every user on this connection, and whether a worker is running.

Only the section on screen is read, 5 seconds after the last read ended. The header is read when Processes or Variables is first shown and on Refresh there, and with every read of Status; elsewhere it says "as of" its time. The rate compares two reads of the status, so the first shows "–".

Reading stops while the tab or the page is hidden, when you choose Pause, after an error (the last rows stay on screen), and after 10 minutes without mouse or keyboard activity. Without that last rule an open monitor would keep a session signed in for ever.

## Permissions

| Permission | Allows | Default roles |
|---|---|---|
| `server.monitor` "Monitor servers" | opening the monitor | Super Administrator, Administrator, Database Administrator |
| `server.kill` "Stop queries and sessions" | Stop Query and Kill Session (needs `server.monitor` too) | the same |

The migration `2026_12_24_000100` gives both to Administrator and Database Administrator on existing installations and changes nothing else in edited roles. On a shared connection a read-write share keeps them when the role has them; a read-only share has neither.

DB Studio adds no privilege on the database server. What a login may see and stop is decided there:

| Engine | To see every session | To stop other users' sessions |
|---|---|---|
| MySQL, MariaDB | `PROCESS` | `CONNECTION_ADMIN` / `CONNECTION ADMIN`, or `SUPER` |
| PostgreSQL | membership in `pg_read_all_stats` | membership in `pg_signal_backend` and in `pg_read_all_stats`, which shows when a session started (superusers' sessions: only a superuser) |
| SQL Server | `VIEW SERVER STATE` | `ALTER ANY CONNECTION` |
| CockroachDB | `VIEWACTIVITY`; status needs `VIEWCLUSTERMETADATA`, settings need `VIEWCLUSTERSETTING` | `CANCELQUERY` |
| Oracle | `SELECT_CATALOG_ROLE` | `ALTER SYSTEM` |

When something is missing, a line says so and figures that cannot be read show "–".

## Stop Query and Kill Session

| Engine | Stop Query | Kill Session | Blocked by |
|---|---|---|---|
| MySQL, MariaDB | `KILL QUERY` | `KILL CONNECTION` | InnoDB lock waits |
| PostgreSQL | `pg_cancel_backend` | `pg_terminate_backend` | `pg_blocking_pids` |
| SQL Server | not available: it can only end the whole session | `KILL` | `blocking_session_id` |
| CockroachDB | `CANCEL QUERY` | `CANCEL SESSION` | not shown |
| Oracle | `ALTER SYSTEM CANCEL SQL` (18c or later) | `ALTER SYSTEM KILL SESSION … IMMEDIATE` | `blocking_session` |
| SQLite | no server to monitor | | |

Both ask first and name the session, its user, host and query. Before anything is stopped the server's list is read again:

- a session that has ended, or whose number now belongs to another session (also after a restart of the server), is not touched ("This session has already ended.");
- Stop Query is refused when the session runs another query than the one you saw;
- system sessions and the monitor's own session are always refused, whatever the browser sends.

Requests for a session that still runs are audited, accepted or not, as `server.query_stopped` and `server.session_killed`, with the session, its user and its database. The query is never audited.

## Secrets

Query texts go through the redactor of the query history. In statements about accounts and credentials, everything after `PASSWORD`, `IDENTIFIED`, `SECRET` or `CREDENTIAL` is replaced by `********`, which also covers text the server cut in the middle of a password. The same happens in any text after a name such as `MASTER_PASSWORD=`, `AWS_SECRET_ACCESS_KEY=` or `PWD=` with a literal value, after `IDENTIFIED BY`, after the user in a URL (`postgresql://user:`), and after procedures such as `sp_addlogin` that take a password by position. Values of variables whose names point to a password, secret, token, key, credential, connection string or shell command are hidden too. This is best effort: a secret that nothing announces, such as a value in `INSERT … VALUES`, cannot be recognised, so give `server.monitor` only to people who may see what others run.

## Limits

- 1,000 sessions, 10,000 characters of each query (Oracle: the first 1,000), 10 seconds for each read, 120 requests a minute for each user.
- A very short gap remains between the last check and the stop. A session could start another query in it. Engines offer nothing to close it.
- PostgreSQL reports only `FETCH … FROM cursor` for programs that read through a cursor, and DB Studio itself does. The original query is then not visible.
- MySQL: the notice about `PROCESS` looks at the account's own privileges. A `PROCESS` that comes from a role is not noticed, and the line may show although every session is listed.
- MySQL 8: lock waits need `SELECT` on `performance_schema`; without it "Blocked by" stays empty.
- Managed servers (Amazon RDS and Aurora, Cloud SQL, Azure) may refuse `KILL`; the server's message is shown.
- CockroachDB: sessions show no database and no blocking session, the status is that of the node this connection uses, and a query that opens a cursor cannot be stopped.
- Oracle: only the instance this connection uses, not a whole RAC. Not verified on a real server.

## API

All under `/api/connections/{connection}/monitor`: `GET processes`, `GET status`, `GET variables`, `GET jobs`, `POST processes/stop` (`id`, `fingerprint`) and `POST processes/kill` (`id`, `identity`). A refused action is a 409 with `session_gone`, `query_changed`, `nothing_running` or `session_protected`.

## Code

- `App\Contracts\Database\ServerMonitorInterface`: the optional driver ability, implemented by a trait beside each driver (`MySqlServerMonitor`, `PostgreSqlServerMonitor`, `SqlServerServerMonitor`, `CockroachDbServerMonitor`, `OracleServerMonitor`).
- `App\Services\Database\ServerMonitorService`: masking (`App\Support\Sql\MonitorMask`), limits, the checks before a stop, and the audit. `ConnectionJobs` lists the background jobs.
- `resources/js/components/workspace/tabs/MonitorTab.vue`, `components/monitor/` and `composables/useMonitorPolling.ts`.
- Integration tests: `tests/Integration/Drivers/ServerMonitorIntegration.php`. They only stop and kill the child process they start themselves.
