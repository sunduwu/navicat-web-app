# Phase 6B — Object Management

Views, materialized views (PostgreSQL), procedures, functions and triggers are created, edited, renamed, dropped and, for routines, run from the workspace. Tables gain Analyze, Optimize and Vacuum. Together with [the table designer](phase-6a-table-designer.md) this completes Phase 6.

An object is edited as its full `CREATE` statement. The server accepts exactly one `CREATE` of the edited kind, builds the engine's plan around it, shows that plan, and runs only what was shown.

## What the user sees

- **Editor tab.** *Edit Definition* on a view, or opening a routine or trigger, shows its `CREATE` statement in the SQL editor.
  - **Preview SQL** shows the statements without running them. **Save** (Ctrl+S) shows the same review first, with the warnings.
  - **Revert** goes back to the loaded text. Unsaved changes make closing the tab or leaving the page ask first.
  - Without the **Modify schemas** permission, the tab is read-only.
- **New objects.** The explorer menu of a database (MySQL, MariaDB, SQLite) or schema (PostgreSQL), or of an object group, has **New View…**, **New Procedure…** and so on. **New Trigger…** is in a table's menu. The tab opens with a template for the engine and becomes the new object's tab once it is saved.
- **Changing the name in the statement** creates a copy under the new name and keeps the original. The review says so.
- **Run** (routines) has one field per IN / INOUT parameter, each with a NULL box. It runs the routine as saved on the server, not the unsaved text. Every result set is shown, followed by the OUT / INOUT values.
- **Explorer actions.** Rename, Drop (the name must be typed exactly), Enable / Disable (PostgreSQL triggers), Refresh (materialized views), and Analyze / Optimize / Vacuum (tables). Each shows its SQL before it runs. Actions the engine lacks are not listed; actions the user may not perform are listed as unavailable with the missing permission.
- **View data.** *Open Data* on a view opens the read-only data tab from Phase 5.
- **Errors.**
  - **Changed by someone else** (`409 schema_stale`): a banner offers **Reload**; the edited text is kept until then.
  - **Failed save** (`422`): the banner names the failed statement, and on MySQL / MariaDB whether the original was restored.

## Endpoints

Under `/api/connections/{connection}/schema/object`. Every endpoint also requires the use of the connection. All are rate limited by `database-schema`, except `/run`, which uses the query limit (`database-query`).

| Method | Path | Permission | Purpose |
|--------|------|------------|---------|
| GET | `/` | use of the connection | `{definition, version, info, parameters}`; without `name`, only the engine's `info` |
| POST | `/preview` | `schema.modify` ¹ | The plan: `statements, warnings, atomic, path, restore, dropOldOverload, destructive, planHash` |
| POST | `/apply` | `schema.modify` ¹ | Runs the plan whose `planHash` was previewed |
| POST | `/action` | `schema.modify` ¹ | `rename`, `drop`, `enable`, `disable`, `refresh`; `dryRun: true` returns the plan only |
| POST | `/maintenance` | `schema.modify` | `analyze`, `optimize`, `vacuum` on a table; `dryRun` as above |
| POST | `/run` | `sql.execute` | Runs a procedure or function with bound arguments |

¹ Saving or refreshing a materialized view also needs `sql.execute`, because it runs the view's query. `schema.modify` alone must not be a way to run arbitrary SQL.

- **Errors.** `422` with `invalid_statement`, `wrong_object`, `object_exists`, `definer_not_allowed` or `unsupported_change`, or the engine's error. `409` with `schema_stale` or `preview_mismatch`. `404 object_not_found`.
- **Failed apply.** `details` holds `status`, `applied`, `failedIndex` and `restored` (null when no restore was needed).
- **Limit.** `DB_CONNECTIONS_SCHEMA_MAX_STATEMENT_BYTES` (262144) is the longest statement accepted.
- **Audit.** `object.save`, `object.action`, `object.maintenance` and `object.run` record the object, the outcome and the duration. Saves and actions record the statement's SHA-256, never its text. Runs record the number of arguments, never their values. Query history stores a routine call with placeholders.

## Checking the statement

`CreateStatementParser` reads the head of the statement with a lexer for the engine, not a regular expression over the text. It refuses anything other than one `CREATE` of a view, routine or trigger: a second statement, another command hidden behind comments, MySQL and MariaDB executable comments (`/*! … */`, `/*M! … */`) in the head, `TEMP` and `IF NOT EXISTS`. The kind, the written schema or database, and a trigger's table must match the edited object. After the statements ran, the server looks the object up in the catalog; if it is missing, the save fails and is undone as the engine allows.

## Per-engine behaviour

| | MySQL / MariaDB | PostgreSQL | SQLite |
|---|---|---|---|
| Kinds | view, procedure, function, trigger | the same plus materialized view (procedures from version 11) | view, trigger |
| Save | Create a copy under a temporary name, drop the copy, `DROP`, statement | `CREATE OR REPLACE`: the statement alone. Otherwise `DROP` + statement | `DROP` + statement |
| Atomic | No. If the statement fails after the `DROP`, the original definition is run again | Yes | Yes |
| Trigger save | `DROP` + statement with restore; no temporary copy, because it would fire on live writes | As above; a disabled, replica or always state is kept | `DROP` + statement |
| Materialized view save | — | `DROP` + statement: data recomputed; indexes, grants and comment dropped | — |
| Rename | Views | Every kind | — |
| Enable / disable | — | Triggers | — |
| Maintenance | Analyze, Optimize | Analyze, Vacuum | Analyze, Vacuum (the whole file) |

- **MySQL `DEFINER`** is shown and run exactly as written. A trigger whose `DEFINER` the account may not set is refused before its `DROP` (`definer_not_allowed`). For views and routines, the temporary copy fails first. An object that already belongs to a definer the account may not set is refused too, whatever its kind, because it could not be restored. The privilege needed is `SUPER` (MySQL, MariaDB up to 10.11), `SET_USER_ID` or `SET_ANY_DEFINER` (MySQL), or `SET USER` (MariaDB 10.5 and later).
- **MySQL session settings.** An edited object is created, and if needed restored, under the `sql_mode` and `collation_connection` it was first created with. New objects use the session's.
- **MySQL restore.** If the connection is lost after the `DROP`, the server connects again and runs the original definition. If that fails as well, the response carries the original text (`error.details.original`) and the editor switches to creating the object again.
- **Triggers on views.** SQLite: a view save creates the view's triggers again, in the same transaction. PostgreSQL: `DROP` + statement is refused when the view has triggers or rules; write `CREATE OR REPLACE VIEW`.
- **PostgreSQL names** must be written with their schema (`schema.name`; `ON schema.table` for triggers), so that the search path cannot decide where an object goes.
- **PostgreSQL overloads.** Changing a routine's arguments with `CREATE OR REPLACE` creates the new signature and drops the old one. If another overload already has that signature, nothing is saved.

## Limitations

- **MySQL 8 is unverified.** The MySQL paths have only been tested against MariaDB 10.1.
- **MySQL / MariaDB saves are not atomic.** For a moment the object does not exist, and other sessions that use it then get an error. Dropping a procedure or function also removes the privileges granted on that routine alone; the review says so.
- **`?` and `:name` in PostgreSQL bodies** are kept as written, here and in the query tab (`PdoPlaceholderEscaper`, see [phase 4](phase-4-sql-workspace.md)).
- **No `DROP … CASCADE`.** When other objects depend on the one being dropped, PostgreSQL refuses and its message is shown.
- **PostgreSQL `DROP` + statement** (no `OR REPLACE`) loses the object's grants and comment. The review says so.
- **Not runnable from the form:** PostgreSQL routines with `VARIADIC` parameters. Run them in a query tab.
- **Several overloads, one name** (PostgreSQL): creating a routine with `CREATE OR REPLACE` under a name already in use is refused; write `CREATE` to add an overload.
- **Not in Phase 6:** MySQL events; PostgreSQL sequences, types, domains, rules and policies; stand-alone index and foreign key screens (both are edited in the table designer); SQL Server, Oracle and CockroachDB (Phase 8).

## Tests

- **Unit** (`tests/Unit/Database/Objects`): the statement parser and the three planners, including smuggled statements and refusals.
- **Driver integration** (`tests/Integration/Drivers`): MariaDB 10.1, PostgreSQL and SQLite. Round trips, create / edit / rename / drop, restore after a failed save and after a lost connection, `sql_mode` kept, rollback, overloads, trigger states, routine runs with OUT values, maintenance.
- **API** (`tests/Feature/Objects`, `tests/Integration/Objects`): permissions, ownership, stale and mismatched plans, audit without statement text; preview and apply of existing objects on MariaDB, PostgreSQL and SQLite.
- **Frontend** (Vitest): the editor, tabs, templates, run panel, dialogs and explorer menus.
