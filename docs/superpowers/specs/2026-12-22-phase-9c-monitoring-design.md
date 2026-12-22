# Phase 9C: server monitor (design)

Status: approach and design approved by the user on 2026-12-22 (in chat). The points marked **(my call)** were settled while writing this and were not discussed. Phase 9 is split in three: 9A (users and access) and 9B (backup and restore) are merged; this is 9C, the last part.

## Intent

A database administrator opens a connection's **Server Monitor** and sees what runs on that server now, including sessions of other programs, and can stop the query that blocks everyone. This is what Navicat's Server Monitor does. A small part shows DB Studio's own background jobs on that connection.

## Goals

- See the server's sessions and their queries, refreshed every 5 seconds, with a pause.
- Stop a query or kill a session, after a confirmation, with an audit entry.
- Read the server's status and variables, with a search.
- See the exports, imports, backups and restores that run on the connection, and whether a worker is running.

## Non-goals

- History, charts, alerts, e-mail, slow-query analysis. Nothing is sampled while no tab is open.
- Changing server variables.
- Scheduled operations other than 9B's backup schedules.
- Cancelling another user's background job. Users cancel their own in the Exports, Imports and Backups tabs.

It would be a failure if the monitor killed the wrong session, showed account passwords, or loaded the server while nobody watches it.

## Approaches

1. **An optional ability of each driver (chosen).** Each driver gets the monitoring reads and the kill of its engine, as it did for export, import and the designers. Database-specific SQL stays in the drivers (CLAUDE.md §15), and an engine without the ability says so.
2. **Fixed SQL per engine in one service, sent through the query runner.** Fewer files, but engine SQL would live outside the drivers, and the runner's paging and value conversion get in the way.
3. **A background sampler that stores snapshots.** It would allow charts and history, but it needs an always-running process with stored credentials in use, and it loads every server all the time. Not asked for.

## What the user sees

Right-click a connection → **Server Monitor…**. It opens one tab per connection, "Monitor: <connection>". The Tools menu has the same item for the connection selected in the explorer. The connection must be connected; otherwise the tab offers **Connect**.

```text
Monitor: Production MySQL                       [⏸ Pause] [⟳ Refresh]  Updated 10:32:05
MariaDB 10.4.32 · up 12 d 4 h · 37 of 151 connections · 212 queries/s
[ Processes ] [ Status ] [ Variables ] [ Background jobs ]
[x] Hide idle   Search: [__________]
 Id    User    Host        Database  State      Time   Blocked by  Query
 812   app     10.0.0.4    shop      executing  00:42              UPDATE orders SET …
 815   app     10.0.0.5    shop      waiting    00:40  812         UPDATE orders SET …
 820   admin   localhost   shop      executing  00:00              (this monitor)
                                        [Stop Query…] [Kill Session…]
```

- **Processes.** Longest-running first. Selecting a row shows its whole query text below the table, with Copy. "Hide idle" is off at first. System sessions and the monitor's own session are shown, but cannot be stopped.
- **Status and Variables.** Name and value, read-only, with a search. Status refreshes with the timer; Variables loads once and on Refresh.
- **Background jobs.** Type, name, user, status, progress and start time of the pending jobs on this connection, from every user, plus the worker's state. **(my call)** Pending means queued or running; finished jobs stay in their own tabs.

### Refreshing

Only the section on screen is read, every 5 s, and never two reads at once: the next one is timed from the end of the last. Reading stops while the tab is not shown, the page is hidden, or the user paused. After an error, reading stops until Refresh, and the last rows stay on screen marked as old.

**(my call)** Reading also pauses after 10 minutes without a mouse or keyboard action, with "Paused: no activity for 10 minutes." Otherwise an open monitor would keep a signed-in session alive for ever and defeat the session expiry.

### Stop and kill

Both ask first. The dialog shows the session's id, user, host and query, and says what happens:

- **Stop Query:** "The query is interrupted. The session stays open."
- **Kill Session:** "The session is closed and its open transaction is rolled back. Its program may show an error."

**The right target.** A session id carries the session's start time where the engine reuses ids, so a later session with the same number is never hit. Stop Query also sends a fingerprint of the query the user saw. The server reads the session again first; if it now runs something else, nothing is stopped and the user is told "This session now runs another query. Nothing was stopped." A very short gap between that check and the stop remains, and is documented.

The server refuses to stop system sessions and the monitor's own session, whatever the client sends.

## Permissions

Two new permissions:

| Permission | Allows | Default roles |
|---|---|---|
| `server.monitor` "Monitor servers" | opening the monitor | Super Administrator, Administrator, Database Administrator |
| `server.kill` "Stop queries and sessions" | Stop Query and Kill Session (needs `server.monitor` too) | the same |

- A migration gives them to Administrator and Database Administrator on existing installations. Nothing else in the edited role map changes.
- On a shared connection **(my call)**: a write share keeps both when the role has them, because such a user can already run the same statements in the SQL editor. A read share has neither.
- The database login's own privileges still decide what the server shows and allows. DB Studio adds no privilege.

## Engines

| Engine | Processes | Stop Query | Kill Session | Blocked by |
|---|---|---|---|---|
| MySQL, MariaDB | `SHOW FULL PROCESSLIST` | `KILL QUERY` | `KILL CONNECTION` | InnoDB lock waits when the login may read them |
| PostgreSQL | `pg_stat_activity` | `pg_cancel_backend` | `pg_terminate_backend` | `pg_blocking_pids` |
| SQL Server | `sys.dm_exec_sessions` and requests | not available: SQL Server can only end the whole session | `KILL` | `blocking_session_id` |
| CockroachDB | `SHOW CLUSTER SESSIONS` | `CANCEL QUERY` | `CANCEL SESSION` | not shown |
| Oracle | `v$session` | `ALTER SYSTEM CANCEL SQL` (18c or later) | `ALTER SYSTEM KILL SESSION` | `blocking_session` |
| SQLite | unavailable: "SQLite has no server to monitor." | | | |

- Oracle is marked "not verified on a real server", as in 8C.
- PostgreSQL counts transactions, not queries, so its rate reads "transactions/s". Oracle's is "executions/s", SQL Server's "batches/s". The rate needs two reads, so the first shows "–".
- When the login sees only part of the sessions, a line above the table says so and names the missing privilege (`PROCESS`, `pg_read_all_stats`, `VIEW SERVER STATE`…). A figure the login may not read is shown as "–", not as an error.

## Security

- **Query text can hold secrets.** It goes through the history's redactor. In addition, for statements about accounts and credentials, everything after `PASSWORD`, `IDENTIFIED`, `SECRET` or `CREDENTIAL` is masked. This covers text the server cut in the middle of a password, and the forms the redactor does not know (SQL Server, Oracle).
- **Variables can hold secrets.** Values of variables whose names point to a password, secret, key, token, credential, connection string or shell command are shown as `********`. PostgreSQL's `primary_conninfo` is one.
- **Audit:** `server.query_stopped` and `server.session_killed`, with the connection, the session id, its user and database, and whether the server accepted it. Query text is never audited.
- **Limits:** at most 1,000 sessions and 10,000 characters of each query are sent. Reads time out after 10 s. Requests are limited to 120 a minute for each user.
- Reads use the existing connection path, so the SSRF policy, TLS and SSH tunnels apply unchanged.

## Testing

- Unit and feature tests with fake drivers: permissions, shares, redaction, the wrong-target refusals, audit, limits.
- Real MariaDB and PostgreSQL: list, stop and kill of sessions the test opened itself. It never touches another session. SQL Server and CockroachDB run when their servers do.
- Vitest for the tab, and a browser check on MariaDB and PostgreSQL.

## Left to the builder

Class and file names, the exact status rows of each engine, layout details that follow the existing tabs, and the wording of small hints.
