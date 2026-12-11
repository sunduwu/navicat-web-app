# Phase 6A — Table Designer (design)

Date: 2026-12-12. Status: draft for approval.

## Intent

Phase 6 of the CLAUDE.md roadmap is Schema Management. It is split into two
PRs, by the user's choice:

- **6A (this document):** the table designer and table-level actions.
- **6B (later):** view, procedure, function and trigger editors.

6A lets a user with the `schema.modify` permission do the following from the
browser, the way they would in Navicat or DBeaver:

- create a table, and change a table's columns, primary key, indexes,
  unique constraints and foreign keys;
- rename, truncate and drop a table.

Every change is shown as SQL before it runs. Users without the permission
keep the current read-only Structure tab.

## Goals

- **Engines:** a visual designer for MySQL, MariaDB, PostgreSQL and SQLite.
  These are the drivers that exist today.
- **Columns:** name, type (with length, precision and scale), nullable,
  default, auto-increment or identity, comment, and order. Column order is
  MySQL/MariaDB only, and SQLite only through a rebuild.
- **Primary key:** defined from the column grid, and may span several columns.
- **Indexes:** create, drop and rename. Each index has a name, its columns in
  order, and unique or not. The index method (BTREE, HASH, GIN, …) is
  selectable where the engine supports it.
- **Foreign keys:** create, drop and modify. Each has a name, its columns, the
  referenced table and columns, and ON UPDATE / ON DELETE.
- **Table options:**
  - all engines: the table comment, where the engine supports one;
  - MySQL/MariaDB only: storage engine, charset and collation.
- **Create table:** the same designer, starting empty.
- **Table actions from the explorer:**
  - Rename and Truncate, each with a confirm dialog;
  - Drop, which requires typing the table name.
- **Preview before apply:** the SQL that will run, and warnings for
  destructive or lossy changes.
- **Apply:** as atomic as the engine allows. A failure reports which statement
  failed and what had already been applied.
- **Audit:** every schema change goes to the audit log, without credentials.
- **Explorer:** its metadata cache is refreshed after a change.

## Non-goals (6A)

- **6B objects:** views, routines and triggers.
- **Unsupported structures:** partitions, and moving a table to another
  schema.
- **Other constraints:** editing check constraints, and exclusion constraints.
- **PostgreSQL types:** creating sequences or custom types; tablespaces.
- **Bulk ALTER:** changing several tables in one save.
- **Other drivers:** SQL Server, Oracle and CockroachDB (Phase 8).

## Anti-goals: failures even if it "works"

- **Silent data loss:**
  - A column rename must never be applied as drop + add.
  - A change that may truncate or lose data must be warned about in the
    preview.
- **Half-applied changes:** a MySQL change left half-applied without the user
  being told exactly what ran.
- **Unseen SQL:** SQL that runs without first being shown in the preview.
  The SQL that runs must be exactly the SQL that was previewed.
- **SQL built in the browser:** DDL built in the frontend, or the backend
  accepting raw SQL from the designer.
- **SQLite rebuild losses:** a rebuild that silently drops indexes, triggers,
  check constraints or foreign keys that existed before.
- **Engine-specific shortcuts:** MySQL-specific DDL leaking into another
  engine. Each driver owns its own DDL.

## Constraints

- **CLAUDE.md rules:**
  - Controllers hold no engine logic.
  - Drivers own their DDL.
  - Identifiers are always quoted by the driver.
  - No fake functionality.
  - Destructive actions need explicit confirmation.
- **Permissions:**
  - `schema.modify` is required for every write endpoint. Today only
    Database Administrator and above have it.
  - The connection-ownership checks stay as in earlier phases.
  - A read-only session (`ReadOnlySessions`) must refuse DDL.
- **MySQL/MariaDB DDL is not transactional.** Each DDL statement commits
  implicitly. A multi-statement change cannot be rolled back.
- **PostgreSQL and SQLite DDL is transactional.**
- **SQLite's `ALTER TABLE` is limited.** It can rename a table, rename a
  column, add a column and drop a column (3.35+). Anything else needs the
  12-step table rebuild from the SQLite docs.
- **Local versions:** MariaDB 10.1 (XAMPP), PostgreSQL, and SQLite through PHP.
  MySQL 8 is not available for testing. Behaviour on MySQL 8 must be
  documented as unverified.
- **Tests:** create and drop only `dbstudio_it_*` databases and files.
- **Checks:** run Pint only on the listed paths, then Larastan level 8,
  PHPUnit, Vitest, vue-tsc and the build. All must be green before commit.

## Approaches considered

1. **Desired-state diff (chosen).** The designer edits a full model of the
   table and sends both the original model and the desired model. Each column,
   index and foreign key carries its original name, so a rename is told apart
   from drop + add. The driver diffs the two and generates engine-specific
   DDL.
   - This is how Navicat and DBeaver behave.
   - It fits Phase 5's pending-changes plus preview/apply pattern.
   - It gives SQLite the final shape that a rebuild needs.
2. **Operation list.** The frontend records operations such as "add column",
   "rename", "drop index", and the backend maps each one to DDL.
   - The backend is simpler.
   - But ordering between dependent operations is fragile.
   - SQLite would still need to compute the final shape.
3. **Browser-generated SQL** sent to query execution. Rejected: it puts
   dialect logic in the frontend and weakens validation and authorization.

The user picked approach 1.

## Design decisions (agreed with the user)

### Where it lives

The Structure tab becomes editable for users with `schema.modify`, and stays
read-only for everyone else. The explorer's context menu gains "New Table" on
a database, or on a schema in PostgreSQL. It opens the same designer with an
empty model.

### Layout

```
[Columns] [Indexes] [Foreign Keys] [Options]        [Preview SQL] [Save]
 #  Name        Type          Len  Null  Default   AI  PK  Comment
 1  id          int                ☐               ☑   ☑
 2  email       varchar       255  ☐
 3  created_at  timestamp          ☑    CURRENT_…
 [+ Add] [− Remove] [↑] [↓]
```

- **Type** is a per-engine dropdown of common types that also accepts free
  text, for example `numeric(10,2)` or `character varying`.
  - The backend validates free-text types against a strict
    grammar: a type name, optional `(n[,m])`, and optional `unsigned` or
    `[]` where the engine allows it.
  - The value is inserted as a type token, never as arbitrary SQL.
- **Default** is either "none", "NULL", a literal (quoted by the driver), or
  an expression.
  - Expressions are limited to a per-engine allowlist, for example
    `CURRENT_TIMESTAMP`, `now()`, `gen_random_uuid()`, numeric literals,
    `true` and `false`.
  - An existing default the designer cannot classify is kept unchanged as
    long as the user does not edit it.
- **Pending changes** are marked, as in Phase 5. A close guard and a
  beforeunload handler protect them.

### Save flow

1. **Preview.** `POST …/schema/table/preview` with the original and desired
   models. The response holds the ordered statements and the warnings. The
   review dialog shows the SQL and the warnings. A destructive warning
   requires ticking "I understand".
2. **Apply.** `POST …/schema/table/apply` with the same payload.
   - The server re-generates the statements.
   - It refuses with 409 if they differ from what the client previewed: the
     client sends a hash of the previewed statements.
   - It also refuses with 409 if the live table no longer matches the
     client's original model. Someone else changed the table in the meantime.
3. **Execution per engine:**
   - **MySQL/MariaDB:**
     - Column, key and index changes for one table are combined into a single
       `ALTER TABLE` statement wherever the server allows it, so the change
       applies entirely or not at all.
     - A table rename is a separate statement, run last.
     - When more than one statement is unavoidable, they run in order and stop
       at the first failure. The error response lists the statements that had
       already been applied.
   - **PostgreSQL:** all statements run in one transaction, which is rolled
     back on any failure.
   - **SQLite:**
     - Changes that `ALTER TABLE` supports use it.
     - Anything else uses the documented rebuild, inside a transaction:
       1. `PRAGMA foreign_keys=OFF`, and `PRAGMA legacy_alter_table` as the
          SQLite docs require;
       2. create the new table;
       3. copy the shared columns;
       4. drop the old table and rename the new one;
       5. recreate the indexes and triggers;
       6. run `PRAGMA foreign_key_check`;
       7. restore the pragmas.
     - If the original `CREATE TABLE` contains things the designer cannot
       represent, the rebuild is refused with a clear message instead of
       guessing. Examples: CHECK constraints, generated columns, or
       `WITHOUT ROWID`.
4. **Afterwards:**
   - The metadata cache for that table and its database is invalidated.
   - The designer reloads from the live structure.
   - The explorer node refreshes.

### Warnings in the preview

At minimum:

- dropping a column, index, foreign key or primary key;
- narrowing a type or its length, precision or scale;
- changing a type between families, for example text to int;
- making a nullable column NOT NULL. The preview notes that existing NULLs
  will fail or be converted, depending on the engine;
- a SQLite rebuild ("table will be recreated");
- MySQL non-atomic multi-statement changes ("cannot be rolled back").

### Table actions

- **Rename:** a confirm dialog with the new name.
- **Truncate:** a confirm dialog that shows the table name. It refuses when
  foreign keys reference the table, unless the engine supports CASCADE and the
  user ticks "cascade". On SQLite, truncate is `DELETE FROM`.
- **Drop:** the user must type the exact table name. The dialog lists the
  foreign keys from other tables that reference this one, as known from
  metadata.
- **Audit log:** each action records the user, the connection, the table and
  the statements.

### Audit

Every apply, rename, truncate and drop writes one audit entry through the
existing `AuditLogger`. The entry holds the generated SQL, which contains no
credentials, plus the outcome. A failure is logged with the failed statement.

### Out of scope inside the designer

- Check constraints are shown read-only on SQLite through the refusal above,
  and on other engines only if already read by the driver.
- Partitions and schema moves.

### Calls made after the builder review

These were settled by the designer's author, not by the user. The user can
override any of them.

1. **Attributes the model cannot represent.**
   - The column model carries these where the engine has them:
     - MySQL/MariaDB: column charset and collation, `ON UPDATE <expr>`,
       `unsigned`/`zerofill`, and `ENUM`/`SET` value lists, which are part of
       the type token;
     - PostgreSQL: collation.
   - These attributes are restated whenever MySQL's `MODIFY`/`CHANGE`
     restates the column. They are never silently dropped.
   - Some objects stay **read-only in the designer**. They may be dropped,
     but not edited:
     - generated columns;
     - expression indexes, prefix-length indexes and PostgreSQL partial
       indexes.
   - Each read-only object shows a lock icon and a tooltip saying why. They
     are carried through the diff untouched.
2. **Unique constraint vs unique index.**
   - **What the user sees:** the Indexes tab shows both as one "Unique" kind.
   - **Existing objects:** the driver records whether each one is a
     constraint or an index, and emits the matching DDL (`DROP CONSTRAINT` or
     `DROP INDEX`).
   - **New uniques:**
     - PostgreSQL: created as a `UNIQUE` constraint;
     - other engines: created as a unique index.
   - **Dependencies:** a PostgreSQL unique or primary key constraint that a
     foreign key depends on cannot be dropped in the designer. The preview
     shows an error that names the dependent foreign key.
3. **PostgreSQL type changes** use `USING "col"::newtype`.
   - The preview warns that the conversion is applied to existing rows.
   - If any row fails, the whole transaction rolls back and nothing changes.
4. **Drop with incoming foreign keys is refused.**
   - The dialog names the referencing tables and constraints.
   - The user must drop those foreign keys first.
   - No CASCADE is offered for Drop in 6A, because CASCADE can reach views
     and other objects that the user cannot see in the dialog.
5. **Read-only sessions.** No new per-connection read-only option. The
   `schema.modify` permission check is the guard, consistent with how
   `QueryExecutionService` decides read-only today.
6. **PostgreSQL auto-increment.**
   - Maps to identity columns (`GENERATED BY DEFAULT AS IDENTITY`, with
     `ADD`/`DROP IDENTITY` to toggle). This needs PostgreSQL 10+.
   - On older servers the AI checkbox is disabled, with a tooltip.
   - Existing `serial` columns are shown as auto-increment. Turning AI off on
     one drops the default, but not the sequence. The preview says so.

## Left to the builder

- **Naming:**
  - names of the classes, enums and data objects (for example a
    `TableDefinition` model and a `SchemaEditorInterface` capability, by
    analogy with `RecordEditorInterface` and `DriverFeature::RecordEditing`);
  - the exact JSON shape of the model and the endpoint paths. They follow the
    existing `connections/{id}/…` and `throttle:*` conventions.
- **Type lists:** the per-engine type lists for the dropdown, and the default
  expression allowlist.
- **Reading table options:** how to read options that the current metadata
  does not expose:
  - MySQL: engine, charset, collation and table comment;
  - PostgreSQL: the table comment;
  - SQLite: the original `CREATE TABLE` SQL for the rebuild checks.
  Extend metadata reading where needed. Keep it per-driver.
- **Frontend structure:**
  - the component breakdown of the designer, which should reuse AG Grid and
    the Phase 5 grid theme where it fits;
  - the review dialog, which should reuse the Phase 5 pattern.
- **Splitting statements:** exactly which MySQL alterations cannot share one
  `ALTER TABLE`, and how to split them.
- **Tests:**
  - unit tests per driver for DDL generation;
  - feature tests for authorization, validation, 409 on a stale model and 409
    on a preview mismatch;
  - integration tests on MariaDB, PostgreSQL and SQLite with `dbstudio_it_*`
    databases;
  - Vitest specs for the designer state.
- **Docs:** `docs/phase-6a-table-designer.md`, with the limitations: no
  MySQL 8 verification, the MySQL non-atomic cases, and the SQLite rebuild
  refusals.
