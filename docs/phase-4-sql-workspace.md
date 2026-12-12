# Phase 4 — SQL Workspace

Query tabs with a Monaco SQL editor. A script runs statement by statement on the server, through the connection's driver. The results come back to a virtualised grid, with per-statement messages, error markers in the editor, a run history and saved scripts.

## What the user sees

```text
[localhost_3306 ▾] [shop ▾] │ ▶ Run  ⌶ Run Current  ■ Stop │ ✦ Format  💾 Save      🔒 Read-only  ☑ Stop on error  [1,000 rows ▾]  History
┌──────────────────────────────────────────────────────────────┬─────────────────────┐
│ 1  SELECT o.id, c.name                                       │ History │ Saved      │
│ 2  FROM orders o JOIN customers c ON c.id = o.customer_id;   │ 🔍 Search history…   │
│ 3  UPDATE orders SET status = 'paid' WHERE id = 7;           │ ✓ shop · 12 ms       │
│ 4  SELECT * FORM orders;   ← red squiggle, hover = message   │   SELECT o.id, …     │
├──────────────────────────────────────────────────────────────┤ ✗ shop · 3 ms        │
│ Result 1 120 │ Messages ●                 120 rows · 4 ms  CSV JSON                 │
│ #  id   name                                                 │                     │
│ 1  7    Ada                                                  │                     │
└──────────────────────────────────────────────────────────────┴─────────────────────┘
```

- **Opening a query tab.**
  - **New Query** (toolbar, File menu, **Alt+Q**) opens a tab on the connection and database of the active tab.
  - **New Query** in the explorer context menu of a connection, database, schema, table or view opens a tab on that connection and database.
  - Every call opens a new tab, titled "Query N" after the highest number open. A saved script opens once: opening it again focuses its tab.
- **Connection and database.** Pickers in the toolbar.
  - The database list re-reads the server when the picker is opened (at most every 5 s), so databases a script created appear.
  - **Run** on a disconnected connection connects first.
- **Running.**
  - **Run** (Ctrl+Enter, F5) runs the whole script, or only the selected text.
  - **Run Current** (Ctrl+Shift+Enter) runs the statement at the cursor. The server finds it with the same splitter that runs scripts, so it handles DELIMITER blocks and routine bodies.
  - **Stop** (Ctrl+Shift+C) cancels the run: see Cancellation below.
  - A timer shows the elapsed time while a run is in flight.
- **Results.**
  - Each result set gets a tab ("Result N" with its row count). **Messages** lists every statement with its status, time, affected rows or row count, and error (with SQLSTATE).
  - After a run, the first result set is shown, or **Messages** when a statement failed.
  - Clicking a statement in **Messages** selects it in the editor.
  - The run summary also shows read-only mode, cancellation, statements not run, and an open transaction that was rolled back.
- **Grid** (AG Grid Community).
  - Virtual rows and columns, sticky header and pinned row numbers.
  - Columns can be resized and moved, and sorted client-side. Sorting is numeric for DECIMAL/BIGINT strings, with NULL first.
  - NULL is shown as dimmed *NULL*. Binary cells show `0xHEX… (size)`.
  - Copy: Ctrl+C copies a cell, Ctrl+Shift+C copies the selected rows as TSV. The right-click menu has Copy Value, Copy Column Name, Copy Rows, Copy Rows with Header and Copy Rows as JSON.
  - A banner says when a result was cut at the row limit.
- **Errors in the editor.** A failed statement is marked with a squiggle, and hovering it shows the engine's message. When the message names a line (MySQL `at line N`, PostgreSQL `LINE N:`), only that line is marked. Positions follow a selection run, so marks land on the selected text.
- **Format** (Ctrl+Shift+F) formats the script or the selection with `sql-formatter` in the engine's dialect, as one undoable edit. Unparseable text (incomplete statements, `DELIMITER` scripts) is left unchanged and reported in Messages.
- **Autocomplete.**
  - Keywords for the engine, plus metadata from the explorer API:
    - After `FROM`/`JOIN`/`UPDATE`/`INTO`/…: tables and views.
    - After `alias.` or `table.`: that table's columns. Aliases are read from the current statement.
    - After `schema.`: that schema's tables.
    - Elsewhere: the statement's columns first, then tables, then keywords.
  - Metadata is cached per tab (and on the server by the Phase 3 cache).
  - Identifiers are quoted for the engine when needed.
- **Save** (Ctrl+S) stores the script on the server, with the tab's connection and database. The first save asks for a name and renames the tab; later saves update it. A dot on **Save** marks unsaved changes.
- **History panel** (toggle **History**).
  - **History**: this user's runs, newest first. It can be limited to this connection, searched (server-side `LIKE`), and paged ("Load more").
  - Double-click a history entry to insert it into the editor. The right-click menu has Insert, Open in New Tab, Copy SQL and Delete. **Clear…** clears this connection's history or all of it (after a confirmation).
  - **Saved**: the saved scripts, with a filter. Clicking a script opens it; the trash icon deletes it (after a confirmation).
- **Export.** With `data.export`, the result header offers **CSV** and **JSON** of the rows shown. Export happens in the browser, from the rows already loaded.
  - The CSV is RFC 4180 with a UTF-8 BOM. Cells starting with `= + - @` are prefixed with `'` (spreadsheet formula injection).
  - **Full Result…** exports every row on the server, in more formats. See [Phase 7A](phase-7a-export.md).
- **Drafts.** A tab's text is kept in `localStorage` (`dbstudio.query-draft.<user>.<tab>`, up to 256 KiB), so a reload restores it. Closing the tab deletes it. Results are never stored client-side.
- **Row limit.** The toolbar picker sets the rows per result set (from `DB_CONNECTIONS_DEFAULT_MAX_ROWS` up to `DB_CONNECTIONS_HARD_MAX_ROWS`). The choice is remembered.
- **Theme.** The editor and grid follow the app's light/dark theme.

## How a run works

`POST /api/connections/{id}/query` → `QueryController::run` → `QueryExecutionService::run`:

1. **Authorize.** The `use` policy (owner + `structure.view`) and `sql.execute`. Then `ensureConnected`: an idle or expired session is `409 not_connected`.
2. **Split.** `SqlSplitter` uses the engine's `SqlDialect`. It handles:
   - `'…'`, `"…"`, `` `…` ``, `[…]`, `E'…'` and `$tag$…$tag$` quoting;
   - `--`, `#` and nested `/* */` comments, and executable comments;
   - `DELIMITER` lines;
   - `BEGIN … END` bodies of MySQL/MariaDB routines, triggers and events, SQLite triggers, MariaDB `BEGIN NOT ATOMIC` and PostgreSQL `BEGIN ATOMIC`.

   Each statement keeps its line/column range (UTF-16 columns, like the editor). In cursor mode only the statement at the cursor is kept.
3. **Database.** It must be one the server lists (refreshed once if unknown, else `422 unknown_database`). For engines that select a database at connect time, the driver opens a handle on it.
4. **Register the run** under its client-generated UUID, with the engine session id (`CONNECTION_ID()` / `pg_backend_pid()`). A reused id is `409 run_in_progress`.
5. **Execute** each statement through `QueryExecutorInterface::executeQuery`, with the driver's statement timeout and read-only mode.
   - Rows are capped per statement (the limit) and per run (`max_total_rows`, `max_result_sets`). After that, statements still run but their rows are not sent (`rowsOmitted`).
   - On error the run stops (with **Stop on error**) or continues. A lost connection always stops it.
   - A cancel flag is checked between statements.
6. **Finish.**
   - A transaction the script left open is rolled back (`transactionRolledBack`), so nothing stays locked between requests.
   - The run is recorded in the history (the statement's text only, in cursor mode) and audited as `sql.run`. The audit entry has the connection, database, counts, status and duration, never SQL text or values.

Each run is self-contained. The connection is opened per request, so `BEGIN … COMMIT`, `USE`, `SET` and temporary tables work within one run but do not carry over to the next.

### Transactions and read-only mode

- **Read-only.** A user without `records.modify` and without `schema.modify` (the Read-Only role) runs every statement read-only, enforced by the engine. The toolbar shows **Read-only**.
  - MySQL/MariaDB: `SET SESSION TRANSACTION READ ONLY`.
  - PostgreSQL: a read-only transaction.
  - SQLite: `PRAGMA query_only`.
- **Read-only cannot be escaped with transactions.** In read-only mode, a statement that opens a transaction (`START TRANSACTION READ WRITE`, `BEGIN`) is rolled back before the next statement. Driver integration tests cover this on all engines.
- **PostgreSQL.** Statements outside a user transaction run in their own transaction with `SET LOCAL statement_timeout`. Inside a user transaction (`BEGIN` … `COMMIT`), each statement gets a savepoint for the row-count probe. A failed statement leaves the transaction aborted, as in `psql`: the next statements report `25P02` until `ROLLBACK`. Transaction-control statements run as written.

### Cancellation

`POST /api/connections/{id}/query/{runId}/cancel` (owner of the run only, else `404 run_not_found`):

1. Sets the run's cancel flag, so no further statement starts.
2. On MySQL/MariaDB and PostgreSQL, opens a second connection and interrupts the running statement (`KILL QUERY <id>`, `pg_cancel_backend(<pid>)`). The session id comes from the registry and is validated: the client never supplies it. PostgreSQL reuses backend pids, so its session id is `pid:backend_start`, and the cancel only signals a backend with that same start time. A run left in the registry by a crashed worker therefore cannot cancel a later, unrelated session.
3. Answers `202 {interrupted}`. The interrupted statement is reported as **Cancelled** and the audit log records `sql.cancel`.

SQLite has no out-of-band cancel: the flag still stops the remaining statements. Cancellation needs a second PHP worker to receive the cancel request while the run is executing (PHP-FPM with more than one worker). `php artisan serve` and `php -S` handle one request at a time, so there Stop only takes effect after the current request finishes.

## API

All endpoints are in the authenticated session API (CSRF, `auth`, `active`) and require `sql.execute`.

| Method | Path | Body / parameters | Returns |
|--------|------|-------------------|---------|
| POST | `/connections/{id}/query` | `runId` (UUID), `sql`, `database?`, `maxRows?`, `stopOnError?`, `cursor?: {line, column}` | `{data: {runId, database, readOnly, cancelled, transactionRolledBack, statementCount, notRun, totalTimeMs, statements: [...]}}` |
| POST | `/connections/{id}/query/{runId}/cancel` | — | `202 {data: {interrupted}}` |
| GET | `/query-history` | `connection?`, `search?`, `page?` | `{data: [entry], meta: {page, lastPage, total}}` (50 per page, SQL preview only) |
| GET | `/query-history/{id}` | — | `{data: entry + sql}` |
| DELETE | `/query-history/{id}` | — | `204` |
| DELETE | `/query-history` | `connection?` | `204` |
| GET | `/saved-queries` | — | `{data: [{id, name, connectionId, database, updatedAt}]}` |
| POST / PUT | `/saved-queries[/{id}]` | `name`, `sql`, `connectionId?` (must be the user's), `database?` | `{data: savedQuery + sql}` |
| GET / DELETE | `/saved-queries/{id}` | — | `{data: savedQuery + sql}` / `204` |

Each statement in a run result carries:
- `index`, `sql` (first 2000 characters), `range {startLine, startColumn, endLine, endColumn}`, `status` (`succeeded`, `failed`, `cancelled`), `timeMs`;
- `hasResultSet`, `columns [{name, type}]`, `rows`, `rowCount`, `truncated`, `rowsOmitted`, `affectedRows`, `messages`;
- `error {code, message, sqlState, engineCode}`.

History entries and saved scripts are scoped to their owner in route binding (another user's id is `404`).

**Errors.**
- `422`: validation (UUID, UTF-8, size, row limit range, control characters in the database name), `empty_script`, `too_many_statements`, `unknown_database`.
- `409`: `not_connected`, `run_in_progress`.
- `404`: `run_not_found`.
- `429`: rate limit (`DB_CONNECTIONS_EDITOR_RUNS` runs per minute; 30 cancels per minute).

## Configuration

| Variable | Default | Meaning |
|----------|---------|---------|
| `DB_CONNECTIONS_DEFAULT_MAX_ROWS` | 1000 | Default rows per result set |
| `DB_CONNECTIONS_HARD_MAX_ROWS` | 50000 | Highest row limit a user may choose |
| `DB_CONNECTIONS_EDITOR_MAX_SCRIPT_BYTES` | 1 MiB | Size of one script |
| `DB_CONNECTIONS_EDITOR_MAX_STATEMENTS` | 500 | Statements per run |
| `DB_CONNECTIONS_EDITOR_MAX_RESULT_SETS` | 20 | Result sets returned per run |
| `DB_CONNECTIONS_EDITOR_MAX_TOTAL_ROWS` | 100000 | Rows returned per run, all result sets together |
| `DB_CONNECTIONS_EDITOR_RUNS` | 60 | Runs per user per minute |
| `DB_CONNECTIONS_EDITOR_HISTORY_LIMIT` | 1000 | History entries kept per user (older ones are pruned) |
| `DB_CONNECTIONS_EDITOR_HISTORY_SQL_BYTES` | 64 KiB | SQL stored per history entry (longer scripts are cut and flagged) |
| `DB_CONNECTIONS_EDITOR_SAVED_LIMIT` | 500 | Saved scripts per user |

The browser gets the row limits and script size from the shared Inertia prop `editor`, so it can check them before sending. The server enforces them regardless.

## Security

- **What the server enforces.**
  - Statements only run through the backend driver, on a connection the user owns, after the policy and `sql.execute` checks.
  - Read-only users are restricted by the database engine itself, not by inspecting SQL text.
  - Statement timeouts come from the connection profile.
  - Per-run row and result-set budgets keep memory bounded.
- **What it does not.** No regular expression decides whether SQL is "safe" (CLAUDE.md §6). The one exception is SQLite, where `SqliteStatementGuard` refuses `ATTACH` and `VACUUM INTO`, which would reach files outside the profile's database. The guard counts statements with the same splitter, so trigger bodies are accepted.
- **Limits of `schema.modify`.** Developers (`records.modify` without `schema.modify`) can still run DDL: separating DML from DDL reliably needs engine privileges. Give such users a database account without DDL rights.
- **Data handling.**
  - Results are never cached server-side.
  - History stores SQL text (it may contain literals the user typed). It is private to its owner, capped, and deletable by the user. Password literals are masked before storing (`SqlSecretRedactor`: MySQL `IDENTIFIED [WITH plugin] BY|AS '…'`, `PASSWORD('…')`, `SET PASSWORD … = '…'`; PostgreSQL `[ENCRYPTED] PASSWORD '…'`), in the SQL and in the error message. The statement still runs as typed. Saved scripts are kept exactly as the user saved them.
  - The `sql` field is exempt from Laravel's TrimStrings, so line/column positions match the editor and saved scripts keep their text.
  - The audit log never contains SQL or values.
  - The cancel endpoint takes the run id only: session ids never come from the client.
- **Database names.** Validated (no control characters) and checked against the server's list before use.

## Tests

- `tests/Unit/Support/Sql/SqlSplitterTest.php`: quoting, comments, `DELIMITER`, routine and trigger bodies, keywords used as identifiers, UTF-16 positions, statement at cursor.
- `tests/Unit/Database/SqliteStatementGuardTest.php`: also trigger bodies, and batches after them.
- `tests/Unit/Support/Sql/SqlSecretRedactorTest.php`: password clauses of MySQL/MariaDB and PostgreSQL, and SQL that must stay unchanged.
- `tests/Feature/Query/QueryApiTest.php` (fake driver): authorization, ordering and history, limits and budgets, stop on error, cursor mode, open-transaction rollback, validation, read-only, cancel ownership, run-id reuse, history privacy, search and pruning, saved scripts CRUD, ownership and limit.
- `tests/Integration/Query/QueryApiIntegrationTest.php` (real servers, `dbstudio_it_*` only):
  - MariaDB: DDL, DML, a `DELIMITER` procedure and `CALL`, transactions, errors, row limit, cursor mode.
  - PostgreSQL: plpgsql `$$` bodies, user transactions, the aborted-transaction state, COMMIT, VACUUM.
  - SQLite: triggers with `CASE`, transactions, `ATTACH` refused.
- Driver integration tests: user transactions, read-only transactions, session ids, and **real cancellation** from a second process (`KILL QUERY` / `pg_cancel_backend`).
- Vitest:
  - `editor/sqlAnalysis.spec.ts`: masking, statement bounds, table references and aliases, completion context, error lines, identifier quoting.
  - `utils/resultFormat.spec.ts`: NULL and binary display, CSV quoting and formula protection, JSON keys, TSV.
  - `composables/useQueryTabs.spec.ts`: numbering, saved scripts opened once (also when saved from a new tab), drafts.
  - `components/editor/QueryResults.spec.ts`: result/messages selection, errors with SQLSTATE, run notices, reveal, export permission.

## Known limitations

- **Nothing persists between runs** (architecture choice A): session variables, `USE`, temporary tables and open transactions end with the run. A transaction left open is rolled back and reported.
- **`?` and `:name` in PostgreSQL SQL** run as written: jsonb `?`, `?|` and `?&`, array slices (`a[lo:hi]`) and function bodies. `PdoPlaceholderEscaper` rewrites a statement that holds them so that PDO does not read them as placeholders; a server error message may therefore quote `E'…'` where the script has `$$…$$`. In code, `??` still means `?` (older scripts were told to write it so), so a custom operator named `??` cannot be used.
- **Multiple result sets.** A `CALL` to a procedure that returns several result sets shows the first one.
- **Stop needs concurrency.** See Cancellation: it needs more than one PHP worker, and SQLite statements cannot be interrupted mid-statement.
- **Developers can run DDL.** `schema.modify` is not enforced on SQL text; use database privileges.
- **Autocomplete metadata.** On PostgreSQL, suggestions cover the current schema (`search_path`) unless a `schema.` prefix is typed. Suggestions are best-effort: the client analysis is not a full parser.
- **Large chunks.** The Monaco (~4 MB, ~1 MB gzip) and AG Grid (~0.9 MB) chunks load only when a query tab opens. Monaco's TypeScript/CSS/HTML/JSON language services are not bundled (`resources/js/editor/monaco.ts`).
- **CSV and JSON cover the loaded rows** (up to the row limit). **Full Result…** has no such limit; see [Phase 7A](phase-7a-export.md).
- **Closing a tab discards its unsaved text.** There is no confirmation. The text of runs remains in the history.
- **Drafts stay in this browser.** Unsaved editor text is kept in `localStorage` for the signed-in user until the tab is closed; on a shared computer, close query tabs (or save the scripts) before leaving.
- **Password masking is best effort.** It covers the credential clauses above; a password written another way (for example inside a string built by a procedure) is stored as typed.
