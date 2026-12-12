# Phase 6B — Object Management (design)

Date: 2026-12-12. Status: draft for approval. Branch: `phase6b-object-management`
(from `main` at f205d01, after the Phase 6A merge).

## Intent

Phase 6 of the CLAUDE.md roadmap is Schema Management. 6A (table designer and
table actions) is merged. 6B finishes the phase. It covers the objects other
than tables (CLAUDE.md §9), so that a user can manage them from the browser
the way they would in Navicat or DBeaver:

- create, edit, drop and run stored procedures and functions;
- create, edit, drop and preview views;
- create, edit, drop and enable/disable triggers;
- the remaining table actions, Analyze and Optimize.

Today (Phase 3) these objects are listed in the explorer. Procedures, functions
and triggers open in a read-only DefinitionTab that shows their `CREATE`
statement. Views only show their columns, in the Structure tab. Nothing can be
changed.

## Decisions made with the user

1. **Editing is SQL-first (user's choice "A").** An object is edited as its
   full `CREATE` statement in a Monaco editor, the way Navicat and DBeaver edit
   routines. There is no form-based routine designer. The only form is the
   parameter form used to *run* a routine.
2. **The whole `CREATE` statement is sent and checked by the server (user's
   choice "1").** The server checks that the text is exactly one statement that
   creates an object of the same kind and the same name as the one being
   edited. It then builds the engine-specific plan around it, which the user
   previews before it runs. The database verifies the result as well (see
   *Save*), so the check does not rest on text matching alone.
3. **The rest of the shape was played back and accepted ("Sakto na").** The
   points marked *(my call)* below were proposed by the designer's author in
   that playback. The user accepted them as a whole and can override any one.

## Goals

- **Engines:** MySQL, MariaDB, PostgreSQL and SQLite, as in 6A. Only objects
  the engine has are offered: SQLite has views and triggers, but no
  procedures or functions.
- **Object editor tab** for views, materialized views (PG), procedures,
  functions and triggers:
  - Monaco editor with the `CREATE` statement, plus Preview SQL, Save and
    (for routines) Run;
  - it replaces the read-only DefinitionTab;
  - users without `schema.modify` get the same tab read-only.
- **New object** from the explorer context menu: "New View…", "New
  Procedure…", "New Function…", "New Trigger…" (on a table, or on the
  Triggers group). The tab opens with an engine-specific template *(my call)*.
- **Save** with a preview of the statements that will run and their
  warnings, a stale check, and a per-engine safe replace (see *Save*).
- **Rename** where the engine has it, as an explorer action:
  - views: MySQL/MariaDB `RENAME TABLE`, PG `ALTER VIEW … RENAME`;
  - PG functions, procedures and triggers: `ALTER … RENAME`.
  Not offered elsewhere.
- **Drop** with the SQL shown and the exact name typed, as for tables in 6A.
- **Run a procedure or function:**
  - a form with one field per IN / INOUT parameter (NULL allowed);
  - results (every result set) shown in the Query tab's result grid;
  - OUT / INOUT values shown after the run.
- **View preview:** "Open Data" opens the existing Phase 5 data tab, which is
  already read-only for views.
- **Materialized views (PG):** edit through `DROP` + `CREATE` in one
  transaction, with a warning that the data is recomputed. A **Refresh**
  action runs `REFRESH MATERIALIZED VIEW`.
- **Triggers:** Enable / Disable on PostgreSQL
  (`ALTER TABLE … ENABLE|DISABLE TRIGGER`), with the state shown in the
  explorer. Not offered on MySQL/MariaDB/SQLite, which have no such switch.
- **Table maintenance** from the table's context menu:
  - MySQL/MariaDB: Analyze (`ANALYZE TABLE`) and Optimize (`OPTIMIZE TABLE`);
  - PostgreSQL: Analyze (`ANALYZE`) and Vacuum (`VACUUM`);
  - SQLite: Analyze (`ANALYZE`) and Vacuum (`VACUUM`, which rebuilds the
    whole database file; the dialog says so).
  The engine's own result messages are shown. The dialog warns that it can
  take long and may lock the table.
- **Explorer refresh** after create, rename, drop and enable/disable, as in 6A.
- **Audit log** entry for every change and every routine run (what is stored:
  see *Calls left to the builder*).

## Non-goals

- MySQL events; PG sequences, custom types, domains, rules and row-level
  security policies.
- Changing the DEFINER / SECURITY of an object beyond what the user writes in
  the statement.
- Debugging or stepping through routines.
- `CASCADE` drops: a drop that other objects depend on fails and the engine's
  error is shown.
- Editing several objects in one save; scripts with several statements (the
  Query tab does that).
- SQL Server, Oracle and CockroachDB (Phase 8).

## Anti-goals: failures even if it "works"

- **Losing the object:** a failed save must never leave the user with neither
  the old nor the new object.
- **A back door to arbitrary SQL:** the object editor must not run anything
  other than one `CREATE` of the edited object's kind (plus the server's own
  drop/restore statements). A user with `schema.modify` but without
  `sql.execute` must not be able to run `DELETE`, `DROP TABLE`, or a second
  statement through it.
- **Silent overwrite:** saving over a definition someone else changed since it
  was opened.
- **Fake support:** showing an action the engine cannot do.

## Permissions

- Read the definition: as today (`structure.view`).
- Create, edit, rename, drop, enable/disable, refresh, analyze/optimize:
  `schema.modify`.
- Run a procedure or function: `sql.execute` *(my call: a routine can change
  data, so it is treated like running SQL)*.
- Saving or refreshing a PG materialized view: `schema.modify` **and**
  `sql.execute` *(call 4)*. Both run the view's query, and any function it
  calls, so with `schema.modify` alone they would be a way to run arbitrary
  SQL. Plain views, routines and triggers are created without running their
  bodies, so `schema.modify` is enough for them. The menu shows the item
  disabled with both permission names when one is missing.
- Routes are rate limited like 6A (`database-schema`).

## Save

The client sends: the object location (connection, database, schema, kind,
name, and table for triggers; for PG routines the identity arguments), the new
statement, and the version (a hash of the definition it was loaded from;
absent for a new object).

### Checking the statement

1. **One statement.** The engine-specific statement splitter from Phase 4
   finds exactly one statement (a trailing `;` is allowed). MySQL-client
   `DELIMITER` lines are not supported; the template and the loaded
   definition do not use them.
2. **Kind and name.** A lexer (not a regex over the raw text) reads the head
   of the statement, skipping comments and the engine's optional clauses:
   - `CREATE [OR REPLACE]` (PG, MariaDB);
   - MySQL `ALGORITHM=…`, `DEFINER=…`, `SQL SECURITY …`;
   - PG `TEMP`/`TEMPORARY` is refused; `MATERIALIZED` and `RECURSIVE` views
     are read;
   - SQLite `IF NOT EXISTS` and `TEMP` are refused.
   It yields the object kind and its (optionally qualified) name. The kind
   must equal the edited kind. The schema/database, when written, must equal
   the location. For a trigger, the `ON <table>` target is read too and must
   equal the location's table.
3. **Name change** in an existing object's statement means **create a copy**:
   the plan creates the new object and keeps the old one *(my call)*. The
   preview says so.
4. **After it runs**, the server reads the object back from the catalog
   (by kind and name) inside the same transaction where the engine allows.
   If it is missing, or of another kind, the change is rolled back (PG,
   SQLite) and the save fails.

### Applying, per engine

| | PostgreSQL | SQLite | MySQL / MariaDB |
|---|---|---|---|
| Transaction | Yes: everything below in one transaction | Yes | No (DDL commits) |
| View | See *PostgreSQL: replace in place when possible* | `DROP VIEW` + statement | Statement under a temporary name first (checks it), drop the temporary copy, then `DROP VIEW` + statement |
| Materialized view | `DROP MATERIALIZED VIEW` + statement (data recomputed; warning) | — | — |
| Function / procedure | See *PostgreSQL: replace in place when possible* | — | Temporary-name check as above, then `DROP` + statement |
| Trigger | `DROP TRIGGER … ON table` + statement | `DROP TRIGGER` + statement | `DROP` + statement, with the restore below. **No temporary trigger** *(call 3)* |

**PostgreSQL: replace in place when possible** *(call 2)*. Without `CASCADE`,
PG refuses to drop a function that a trigger, view, default or index uses, or
a view that another view uses, so drop + create would make the most common
edits impossible (every trigger function). Therefore:

- If the user's statement says `CREATE OR REPLACE` and it keeps the object's
  identity (same name; for routines the same identity argument types, as PG
  resolves them), the plan is the statement alone, in a transaction, with no
  `DROP`. PG itself decides whether the replacement is allowed (return type
  unchanged, view columns only appended, …); if it refuses, the transaction
  rolls back and the engine's message is shown, with a hint that the change
  needs the object to be dropped first, which other objects prevent.
- Otherwise (no `OR REPLACE`, or a changed identity), the plan is
  `DROP … (identity args)` + statement in one transaction. If other objects
  depend on the old one, PG refuses the `DROP` and everything rolls back.
- Materialized views have no `OR REPLACE`: always drop + create.
- The preview says which path was taken.

**MySQL restore (all kinds):** if the final `CREATE` fails after the `DROP`,
the server runs the original definition (as read before the save) again and
reports both the failure and whether the restore succeeded. The temporary
name is `__dbstudio_tmp_<random>`. The temporary copy is always dropped, also
on failure. Temporary copies are made only for views, procedures and
functions, which do nothing until called. A temporary trigger would fire on
other sessions' writes to the live table, so triggers never get one
*(call 3)*.

**MySQL `DEFINER`** *(call 1)*. The definition is loaded exactly as
`SHOW CREATE` returns it, `DEFINER` included, and the server never adds,
removes or changes that clause: what the user's statement says is what runs.
Recreating an object whose definer is another account needs SUPER (MariaDB,
MySQL 5.7) or SET_USER_ID / SET_ANY_DEFINER (MySQL 8). So that a save can never
drop an object it cannot restore:

- for views and routines the temporary-name copy is created with the same
  definer, so a missing privilege fails there, before any `DROP`;
- for triggers (no temporary copy), the server checks before the `DROP` that
  the statement's definer is `CURRENT_USER()` or that the account holds the
  privilege, and refuses (`definer_not_allowed`) otherwise;
- the error tells the user to remove or change the `DEFINER` clause
  themselves, noting that for `SQL SECURITY DEFINER` objects this changes
  whose privileges the object runs with.

A new object (no version) skips the `DROP`. If an object of that kind and
name already exists, the save is refused before anything runs.

### Stale check and preview

- Every save re-reads the live definition and compares its hash with the
  client's version: a mismatch is `409 schema_stale`, as in 6A. The editor
  keeps the user's text and offers Reload.
- `POST …/preview` returns the statements that will run (including drop,
  temporary copy and restore steps), warnings, whether it is atomic, and a
  plan hash. `POST …/apply` takes the plan hash and refuses
  (`409 preview_mismatch`) if the plan built at apply time differs.
- Warnings: non-atomic (MySQL), "creates a copy" (name changed),
  "materialized view data is recomputed", "objects that depend on this one
  may fail" (PG drop+create of a view used by other views fails as a whole,
  so that one is an error, not a warning).

## Run a routine

- The form is built from the routine's parameters, read from the catalog
  (name, mode IN/OUT/INOUT, type). A field is empty-string, a value, or NULL.
- Values are bound, never interpolated:
  - PG function: `SELECT * FROM schema.fn($1, …)`;
  - PG procedure: `CALL schema.proc($1, …)` (OUT values come back as a row);
  - MySQL function: `SELECT db.fn(?, …)`;
  - MySQL procedure: `CALL db.proc(?, @p1, …)` with OUT/INOUT passed through
    session variables in the same connection, then
    `SELECT @p1, …` to read them.
- Runs through the Phase 4 execution path: per-request connection, query
  timeout, row limits, cancellation, query history ("Run" entries).
- Multiple result sets (MySQL procedures) are shown as result tabs, as the
  Query tab does today if it does; otherwise the first set plus a message
  *(builder to check)*.

## Rename, drop, enable/disable, refresh, maintenance

- Each is an action endpoint with a dry-run that returns the SQL, as 6A's
  table actions.
- Drop requires `confirmName` equal to the object name (not for dry-runs,
  per the 6A fix).
- Maintenance statements that cannot run in a transaction (PG `VACUUM`,
  SQLite `VACUUM`) run outside one. Their output (MySQL's `Msg_type`/
  `Msg_text` rows, PG notices where available) is returned as messages.

## UI

```
┌ public.get_total(integer) · Function ───── [Run…] [Preview SQL] [Save] ┐
│ CREATE OR REPLACE FUNCTION public.get_total(p_id integer)               │
│  RETURNS numeric LANGUAGE sql AS $$ SELECT … $$                          │
├──────────────────────────────────────────────────────────────────────────┤
│ Run: p_id [ 42      ] [NULL]   [Run]                                     │
│ ┌ Results ┐ ┌ Messages ┐                                                 │
└──────────────────────────────────────────────────────────────────────────┘
```

- The editor tab reuses the Query tab's Monaco setup (highlighting,
  formatting) but not its run-script behaviour.
- Unsaved edits are guarded on close and on Reload, as in 6A.
- Save opens a review dialog like 6A's SchemaReviewDialog (statements,
  warnings, non-atomic banner).
- After the first save of a new object, the tab becomes that object's tab.
- The explorer context menus gain: New View/Procedure/Function/Trigger…,
  Rename…, Drop…, Enable/Disable (PG triggers), Refresh (PG materialized
  views), Analyze…/Optimize…/Vacuum… (tables). Items the engine lacks are not
  shown; items the user lacks permission for are shown disabled with the
  permission hint, as in 6A.

## Reading definitions

- New: view definitions (MySQL `SHOW CREATE VIEW`, PG `pg_get_viewdef` wrapped
  as `CREATE OR REPLACE VIEW … AS`, materialized views as
  `CREATE MATERIALIZED VIEW … AS`, SQLite `sqlite_master.sql`).
- Existing Phase 3 readers for routines and triggers are reused. Where they
  return something other than a complete, runnable `CREATE` statement (for
  example MySQL `SHOW CREATE` output with a DEFINER the user cannot set),
  the reader is adjusted so that loading and saving an unchanged object is a
  no-op round trip.
- The version is a hash of the definition text as read.

## Testing

- Unit: the statement head lexer per engine (kinds, qualified names, quoted
  names, comments, optional clauses, refusals), plan building per engine.
- Feature: API permissions, validation, stale/mismatch, refusals (wrong kind,
  wrong name, two statements, non-CREATE statements), audit.
- Integration (MariaDB 10.1, PostgreSQL, SQLite; MySQL 8 unverified per the
  user): create/edit/rename/drop of each object kind; MySQL restore after a
  failing `CREATE`; PG drop+create rollback; run with IN/OUT parameters;
  enable/disable; analyze/optimize/vacuum.
- Vitest: editor tab, run form, action dialogs, explorer menu builders.
- Browser check on all three engines.

## Calls made after the builder review

These were settled by the designer's author, not by the user, from the
anti-goals and decisions above. The user can override any of them.

1. **MySQL DEFINER is kept as read; saves that could not be restored are
   refused before the `DROP`** (see *MySQL `DEFINER`*).
2. **PostgreSQL replaces in place when the statement says `CREATE OR REPLACE`
   and keeps the identity**, so trigger functions and views used by other
   views can be edited (see *PostgreSQL: replace in place when possible*).
3. **No temporary trigger on MySQL/MariaDB**: triggers use `DROP` + statement
   with restore, because a temporary trigger would fire on live writes.
4. **Materialized-view save and Refresh also need `sql.execute`**, closing an
   indirect route to arbitrary SQL.

## Calls left to the builder

- Whether the audit log stores the statement text (it may contain literals)
  or only kind, name and outcome. Default: kind, name, outcome and a hash of
  the statement.
- Exact templates for new objects per engine.
- How multiple result sets are shown, depending on what the Query tab
  already supports.
