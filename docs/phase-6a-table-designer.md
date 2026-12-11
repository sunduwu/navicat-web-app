# Phase 6A — Table Designer

A visual editor for a table's structure: columns, primary key, indexes (including unique), foreign keys and table options. It also covers creating, renaming, truncating and dropping tables. Every change is shown as engine-specific SQL before it runs. The server applies exactly the SQL that was previewed, or nothing.

Phase 6B (views, routines, triggers and stand-alone index/foreign key management) is not part of this phase.

## What the user sees

```text
orders  Table · localhost_5432 · shop.sales                        [Open Data] [⟳]
Name [orders            ]  Unsaved changes          ↶ Revert  ⧉ Preview SQL  [💾 Save]
Columns 4 │ Indexes 1 │ Foreign Keys 1 │ Options
 #  Name        Type           Null  Default              AI  PK  Comment      −
 1  id          integer        ☐     none                 ☑   🔑               −
 2  email       varchar(191)   ☐     none                     ·                −
 3  created_at  timestamp      ☑     expression [now()]       ·                −
 🔒 total       numeric        ☑     = price * qty  (generated: drop only)     −
+ Add Column  ↑ ↓
```

- **Opening.**
  - Users with the **Modify schemas** permission get the designer in a table's Structure tab. Views, and users without the permission, keep the read-only structure view.
  - **New Table…** is in the explorer menu of a database (MySQL, MariaDB, SQLite) or of a schema (PostgreSQL). It opens a designer tab. After the table is created, that tab is replaced by the new table's Structure tab.
  - The explorer menu of a table has **Rename…**, **Truncate…** and **Drop…**. Without the permission these items are shown as unavailable, with the reason.
- **Editing.**
  - **Columns:** name, type (free text, suggestions from the engine), NULL, default (none, NULL, value or expression), auto increment, primary key and comment. Columns can be reordered where the engine supports it.
  - **Indexes:** name, ordered column list, kind (Index or Unique) and method (PostgreSQL).
  - **Foreign keys:** columns, referenced schema/table/columns, and ON UPDATE / ON DELETE.
  - **Options:** comment, plus engine, charset and collation on MySQL/MariaDB. Check constraints and the foreign keys of other tables that reference this one are shown read-only.
- **Problems** such as a duplicate column name, a missing type or an empty index are listed, and they block the preview until fixed.
- **Save** (Ctrl+S) previews first. The review dialog lists the statements and the warnings.
  - Destructive warnings (a dropped column, index or table, or a narrowing type change) need **I understand that data will be lost** to be ticked before **Apply** is enabled.
  - A plan that cannot run in one transaction (MySQL/MariaDB DDL) says so: if a statement fails, the ones before it stay applied.
  - A SQLite rebuild (copy into a new table) is announced.
- **Preview SQL** shows the same SQL without applying it.
- **Errors.**
  - **Changed by someone else** (`409 schema_stale`): the table no longer matches the structure that was loaded. A banner offers **Reload**, and the edits are kept until then.
  - **Failed apply** (`422`): the banner names the failed statement ("Statement 2 of 3 failed: …"). It also lists the statements that were already applied (MySQL/MariaDB only; transactional engines apply nothing).
- **Unsaved changes** make closing the tab or leaving the page ask first.
- **Drop** needs the table name typed exactly. Rename and drop close the table's open tabs. After every change, the explorer reloads that database's table list.

## Endpoints

All of these are under `/api/connections/{connection}/schema/table`. They are rate limited by `database-schema`, which allows `DB_CONNECTIONS_SCHEMA_REQUESTS` requests per user per minute (default 60).

| Method | Path | Permission | Purpose |
|--------|------|------------|---------|
| GET | `/?database=&schema=&table=` | use of the connection | `{definition, version, info, referencedBy}` |
| GET | `/?database=&schema=` (no table) | use of the connection | Engine info only (types, default expressions, options), for a new table |
| POST | `/preview` | `schema.modify` | The plan: `statements, warnings, atomic, rebuild, destructive, empty, planHash` |
| POST | `/apply` | `schema.modify` | Runs the plan whose `planHash` was previewed |
| POST | `/action` | `schema.modify` | `rename` / `truncate` / `drop`; `dryRun: true` returns the plan only |

- **The change request.**
  - It carries the target (`database`, `schema`, `table`, which is null for a new table), the desired `definition` and `baseVersion`.
  - `baseVersion` is the version that was read. It must still match the live table, or the request is refused with `409 schema_stale`.
- **Apply.**
  - Apply plans again on the server. If the new plan's hash differs from `planHash`, the request is refused with `409 preview_mismatch`.
  - The server never runs SQL sent by the browser. It only runs SQL that it generated itself from a validated definition.
- **Errors.**
  - `422` with `code` set to `invalid_definition`, `rename_conflict`, `unsupported_change`, `rebuild_refused`, `referenced_table` or `query_failed`. An apply failure also returns `details.applied` and `details.failedIndex`.
  - `404 object_not_found` when the table does not exist.
- **Limits.**
  - `DB_CONNECTIONS_SCHEMA_MAX_COLUMNS` (1000), `…_MAX_INDEXES` (256) and `…_MAX_FOREIGN_KEYS` (256).
  - Names are at most 128 characters, with no control characters.
- **Audit.**
  - Each applied or failed change writes a `schema.change` audit entry: connection, database, schema, table, action, status (`succeeded` / `failed` / `partial`), the SQL, the failed index and the duration.
  - Credentials are never logged.

## How it works

- **Desired-state diff.**
  - The driver reads the live table as a `TableDefinition`. Its version is a SHA-256 over the canonical form.
  - The designer sends back the full desired definition. `TableDiff` matches columns, indexes and foreign keys by original name, so renames are detected rather than treated as drop + add.
  - Each engine's `SchemaGenerator` then emits the DDL. Engine-specific code lives only in the drivers (`MySqlSchemaEditing`, `PostgreSqlSchemaEditing`, `SqliteSchemaEditing` and their generators).
- **Unrepresentable things are preserved.**
  - These are locked: generated columns, expression/prefix/partial indexes and exclusion constraints. They can only be dropped.
  - Defaults the designer cannot express (for example a function call outside the allowlist) are kept unchanged ("keep as is").
  - SQLite triggers and indexes are recreated after a rebuild.
- **Execution.**
  - PostgreSQL and SQLite run the whole plan in one transaction.
  - MySQL/MariaDB DDL commits implicitly, so plans run statement by statement and a failure reports what was applied.
  - SQLite `PRAGMA foreign_keys` statements run outside the transaction. `PRAGMA foreign_key_check` runs inside it, and any violation rolls the rebuild back.

## Per-engine behaviour

| | MySQL / MariaDB | PostgreSQL | SQLite |
|---|---|---|---|
| Rename column | `CHANGE COLUMN` with the full column definition, which keeps ON UPDATE, charset and collation | `RENAME COLUMN` | `RENAME COLUMN` (3.25+), otherwise rebuild |
| Type change | `MODIFY COLUMN` | `ALTER … TYPE`; `USING col::type` only across type families, so a narrowing that does not fit fails instead of truncating | Rebuild |
| Column order | Yes (`FIRST` / `AFTER`) | No (new columns go last) | Rebuild |
| Auto increment | `AUTO_INCREMENT` | Identity (`GENERATED BY DEFAULT AS IDENTITY`, PG 10+); serial columns are read as AI | `INTEGER PRIMARY KEY AUTOINCREMENT` (rebuild) |
| Unique | Unique index | New uniques are constraints; existing unique indexes stay indexes | Unique index |
| Transactions | No (DDL auto-commits) | Yes | Yes |
| Table options | comment, engine, charset, collation | comment | — |

## Limitations

- **MySQL 8 is unverified.** The MySQL family has only been tested against MariaDB 10.1, because no MySQL 8 server was available. MySQL 8 paths (for example `DEFAULT_GENERATED` expression defaults and `RENAME INDEX`) follow the documentation and are covered by unit tests only.
- **MySQL/MariaDB changes are not atomic.** A multi-statement plan that fails halfway leaves the earlier statements applied. The review dialog and the failure banner say so, and the designer reloads the live table.
- **SQLite rebuilds are refused** when they would lose something the designer cannot carry over: CHECK constraints, generated columns, `WITHOUT ROWID`, column collations, or `ON CONFLICT` / `DEFERRABLE` clauses. A rebuild that renames or drops names is also refused while the table has triggers or locked (expression or partial) indexes. A rebuild that renames the table, or renames or drops a column that another table's foreign key references, is refused too: SQLite would leave that foreign key pointing at a name that no longer exists. Save the rename on its own; SQLite then updates the references itself. Make such changes in a Query tab. Changes SQLite can do in place (rename table or column, add column, drop column on 3.35+, indexes) do not need a rebuild.
- **PostgreSQL** cannot reorder columns. A column used by a view cannot change type (the engine refuses it, and nothing is applied). Turning auto increment off on a `serial` column drops its default but keeps the sequence, with a warning.
- **No `DROP … CASCADE`.**
  - Dropping a table, or truncating one without cascade, is refused while foreign keys of other tables reference it.
  - The referencing keys are listed.
  - A unique key or index that a foreign key depends on cannot be dropped.
- **Not in 6A:** stand-alone index or foreign key screens, views, routines, triggers, partitions, table-level check constraint editing, and MySQL `ALGORITHM` / `LOCK` options.

## Tests

- **Unit** (`tests/Unit/Database/Schema`): definition validation, the diff, warnings, and the three generators, including hostile identifiers.
- **Driver integration** (`tests/Integration/Drivers`): read, plan and apply against MariaDB 10.1, PostgreSQL and SQLite. Covers add/rename/retype columns with the data kept; indexes and foreign keys; create/rename/drop with hostile names; failed plans; incoming foreign keys; SQLite rebuilds and refusals; PG `USING` rollback; serial/identity.
- **API** (`tests/Feature/Schema/SchemaApiTest.php` and `tests/Integration/Schema`): permissions, ownership, stale and mismatched plans, failed apply, refused drop/truncate, audit without credentials, cache flush and validation.
- **Frontend** (Vitest): `useTableDesigner`, `TableDesigner`, `StructureTab` (read-only versus designer), `TableActionDialog` and `explorerNodes`.
