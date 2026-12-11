# Phase 6A Table Designer Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Users with `schema.modify` can create and alter tables, and rename,
truncate and drop them, from DB Studio. This covers MySQL/MariaDB, PostgreSQL
and SQLite. Every change is shown as SQL before it runs.

**Architecture:**
- **Diff:** the designer sends the desired `TableDefinition` plus the
  `version` hash of the definition it loaded.
  - The server re-reads the live definition, refuses with 409 if the hash
    changed, and diffs live against desired.
  - The diff is engine-agnostic (`TableDiff`).
- **Generators:** a pure per-engine generator turns the diff into a
  `SchemaChangePlan`: statements, warnings, and whether the plan is atomic.
- **Driver:** reads definitions and executes plans: one transaction on
  PostgreSQL and SQLite, statement by statement on MySQL.
- **Service and controller:** `SchemaManagementService` handles
  authorization, audit and cache invalidation. The controller stays thin.

**Tech Stack:** Laravel 12 / PHP 8.2, PDO drivers, PHPUnit 11, Larastan
level 8, Vue 3 + TS, Pinia, Tailwind v4, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-12-phase-6a-table-designer-design.md`.
Read it first. The section "Calls made after the builder review" is binding.

## Global Constraints

- **Never commit unless the user asks.** The "Commit" step of each task is
  replaced by "leave changes uncommitted". Never use `git stash`.
- **Branch:** `phase6a-table-designer`.
- **PHP:**
  - `declare(strict_types=1)` in every new PHP file;
  - PSR-12;
  - constructor DI;
  - controllers hold no engine logic, and drivers own all DDL.
- **Identifiers** are always quoted with the driver's `quoteIdentifier()`.
  Literals use the driver's `literal()`. Free-text types pass the type grammar
  (Task 1) and are emitted as a token, never as raw SQL.
- **Permissions:**
  - write endpoints need `Gate::authorize('use', $connection)` plus
    `Permission::ModifySchema`;
  - reading a definition needs only `use`.
- **Secrets:** never log or return credentials. Audit entries use
  `AuditLogger::record()` with scalar context only.
- **Tests:**
  - create and drop only `dbstudio_it_*` databases and files;
  - never modify `php.ini`; run PHP with `php -d extension=pdo_pgsql`;
  - never print values from `.env.testing`.
- **Checks before saying any task is done:**
  - `vendor/bin/pint app routes bootstrap/app.php config/database-connections.php tests`.
    Never run Pint on the whole project.
  - `vendor/bin/phpstan analyse` (level 8): no errors.
  - `php -d extension=pdo_pgsql vendor/bin/phpunit`
  - `npm run test -- --run`, `npx vue-tsc --noEmit` and `npm run build`
- **Engine scope:** MySQL 8 cannot be tested here. Document MySQL behaviour
  as verified on MariaDB 10.1 only.
- **Errors** are rendered as `{error:{code,message}}`. Add these to the
  status map in `bootstrap/app.php` (default 422):
  - `schema_stale` → 409
  - `preview_mismatch` → 409

## Review Focus

1. **Rename and retype in one save on MySQL.** `email` renamed to
   `email_address` and widened from varchar(100) to varchar(255) must become
   one `CHANGE` clause, with the data kept. Owner: Task 3.
2. **Hostile identifiers.** Names containing `` ` ``, `"`, `'`, spaces, `;`
   or non-ASCII must round-trip in every engine. Owners: Tasks 3–5 (unit),
   Task 6 (integration).
3. **Rename cycles and name reuse.** Swapping `a`↔`b`, or renaming `a`→`b`
   while dropping `b`, in one save is refused with `rename_conflict` and
   "Save the renames in two steps". It never collides half-way. Owner: Task 2.
4. **Columns that no longer exist.**
   - An index or foreign key that names a column dropped in the same save is
     refused with `invalid_definition`.
   - One that names a renamed column uses the new name.
   - Owner: Task 2.
5. **A table with zero columns,** whether created empty or with every column
   removed, is refused with "A table needs at least one column". Owner:
   Task 2.

---

## File Structure

**Backend: new files**

| Path | Responsibility |
|---|---|
| `app/Data/Database/Schema/TableDefinition.php` | Full editable model of one table, plus `fromArray`/`toArray` and `version()` |
| `app/Data/Database/Schema/ColumnDefinition.php` | A column, with `originalName` and locked state |
| `app/Data/Database/Schema/DefaultValue.php` | The default and its kind |
| `app/Data/Database/Schema/IndexDefinition.php` | Index or unique, with `constraint` flag and locked state |
| `app/Data/Database/Schema/ForeignKeyDefinition.php` | A foreign key |
| `app/Data/Database/Schema/TableOptions.php` | comment, engine, charset, collation |
| `app/Data/Database/Schema/SchemaChangePlan.php` | statements, warnings, atomic, rebuild, `hash()` |
| `app/Data/Database/Schema/SchemaWarning.php` | code, message, destructive |
| `app/Data/Database/Schema/SchemaApplyResult.php` | the applied statements and the failure point |
| `app/Data/Database/Schema/ReferencingForeignKey.php` | an incoming foreign key: name and source table |
| `app/Data/Database/Schema/SchemaLimits.php` | config limits |
| `app/Enums/DefaultKind.php` | `None`, `Null`, `Literal`, `Expression`, `Preserved` |
| `app/Enums/IndexKind.php` | `Index`, `Unique` |
| `app/Enums/TableAction.php` | `Rename`, `Truncate`, `Drop` |
| `app/Contracts/Database/SchemaEditorInterface.php` | Driver capability |
| `app/Exceptions/Database/SchemaChangeRejectedException.php` | extends `DataRequestRejectedException` |
| `app/Services/Database/Schema/DefinitionValidator.php` | Engine-agnostic validation and the type grammar |
| `app/Services/Database/Schema/TableDiff.php` | live vs desired → `TableChanges` |
| `app/Services/Database/Schema/TableChanges.php` | the diff result (readonly lists) |
| `app/Services/Database/Schema/WarningRules.php` | engine-agnostic warnings |
| `app/Drivers/MySQL/MySqlSchemaGenerator.php` | MySQL DDL |
| `app/Drivers/PostgreSQL/PostgreSqlSchemaGenerator.php` | PostgreSQL DDL |
| `app/Drivers/SQLite/SqliteSchemaGenerator.php` | SQLite DDL, including the rebuild |
| `app/Services/Database/SchemaManagementService.php` | read, preview, apply, actions |
| `app/Http/Requests/Schema/TableDefinitionRequest.php` | preview and apply payload |
| `app/Http/Requests/Schema/TableActionRequest.php` | rename, truncate and drop payload |
| `app/Http/Controllers/Api/SchemaController.php` | the schema endpoints |
| `app/Http/Presenters/SchemaPresenter.php` | the JSON shapes |
| `docs/phase-6a-table-designer.md` | the phase document |

**Backend: modified files**
- `app/Enums/DriverFeature.php`: add `SchemaEditing = 'schema_editing'`.
- The three drivers and `AbstractPdoDriver`: implement `SchemaEditorInterface`.
- `bootstrap/app.php`: the rate limiter and the status map.
- `config/database-connections.php`: a `schema` section.
- `routes/api.php`.
- `.env.example`.
- `README.md`.
- `tests/Fixtures/Drivers/FakeDriver.php`: implement
  `SchemaEditorInterface` with scripted results.

**Frontend: new files**
- `resources/js/types/schema.ts`
- `resources/js/services/schema.ts`
- `resources/js/composables/useTableDesigner.ts` and its `.spec.ts`
- `resources/js/components/designer/TableDesigner.vue`
- `resources/js/components/designer/ColumnsEditor.vue`
- `resources/js/components/designer/IndexesEditor.vue`
- `resources/js/components/designer/ForeignKeysEditor.vue`
- `resources/js/components/designer/TableOptionsEditor.vue`
- `resources/js/components/designer/SchemaReviewDialog.vue`
- `resources/js/components/dialogs/TableActionDialog.vue`
- `resources/js/components/workspace/tabs/NewTableTab.vue`
- Specs next to the components: `TableDesigner.spec.ts`,
  `TableActionDialog.spec.ts`.

**Frontend: modified files**
- `utils/routes.ts`
- `types/workspace.ts`: add the `'new-table'` tab kind.
- `tabRegistry.ts`
- `composables/useObjectTabs.ts`: `openNewTable`, `newTableParams`.
- `StructureTab.vue`: editable designer when the user may change the schema.
- `ExplorerPanel.vue`: the menu items.
- `WelcomeTab.vue`: phase status.

---

### Task 1: Schema data model, contract and validator

**Files:**
- Create: everything under `app/Data/Database/Schema/`
- Create: `app/Enums/DefaultKind.php`, `app/Enums/IndexKind.php`,
  `app/Enums/TableAction.php`
- Create: `app/Contracts/Database/SchemaEditorInterface.php`
- Create: `app/Exceptions/Database/SchemaChangeRejectedException.php`
- Create: `app/Services/Database/Schema/DefinitionValidator.php`
- Modify: `app/Enums/DriverFeature.php`
- Modify: `config/database-connections.php`, adding:
  `'schema' => ['max_columns' => env(...,1000), 'max_indexes' => 256, 'max_foreign_keys' => 256, 'requests_per_minute' => env(...,60)]`
- Test: `tests/Unit/Database/Schema/TableDefinitionTest.php`
- Test: `tests/Unit/Database/Schema/DefinitionValidatorTest.php`

**Interfaces (produces):**
- `ColumnDefinition`:
  ```php
  __construct(string $name, ?string $originalName, string $type, bool $nullable,
      DefaultValue $default, bool $autoIncrement = false, ?string $comment = null,
      ?string $charset = null, ?string $collation = null, ?string $onUpdate = null,
      ?string $generationExpression = null, ?string $lockReason = null)
  ```
  plus `locked(): bool`, which is `$lockReason !== null`.
  - `originalName === null` means a new column.
  - `type` is the full token, for example `varchar(255)`, `int unsigned`,
    `enum('a','b')` or `numeric(10,2)`.
- `DefaultValue`:
  - `__construct(DefaultKind $kind, ?string $value = null)`
  - static `none()` and `null()`
- `IndexDefinition`:
  ```php
  __construct(string $name, ?string $originalName, list<string> $columns,
      IndexKind $kind, ?string $method = null, bool $constraint = false,
      ?string $lockReason = null, ?string $definition = null)
  ```
  `definition` holds the raw SQL of a locked index. It is recreated verbatim
  in a SQLite rebuild.
- `ForeignKeyDefinition`:
  ```php
  __construct(string $name, ?string $originalName, list<string> $columns,
      ?string $referencedSchema, string $referencedTable,
      list<string> $referencedColumns, ?string $onUpdate, ?string $onDelete)
  ```
- `TableOptions`:
  `__construct(?string $comment = null, ?string $engine = null, ?string $charset = null, ?string $collation = null)`
- `TableDefinition`:
  ```php
  __construct(TableReference $table, list<ColumnDefinition> $columns,
      list<string> $primaryKey, list<IndexDefinition> $indexes,
      list<ForeignKeyDefinition> $foreignKeys, TableOptions $options,
      ?string $primaryKeyName = null, list<string> $checkConstraints = [],
      ?string $originalSql = null)
  ```
  plus:
  - `fromArray(array $data, TableReference $table): self`
  - `toArray(): array`
  - `version(): string`, the sha256 of the canonical JSON of `toArray()`.
- `SchemaWarning`: `__construct(string $code, string $message, bool $destructive)`
- `SchemaChangePlan`:
  ```php
  __construct(list<string> $statements, list<SchemaWarning> $warnings,
      bool $atomic, bool $rebuild = false)
  ```
  plus `hash(): string`, the sha256 of `implode("\n", $statements)`.
- `SchemaApplyResult`:
  ```php
  __construct(bool $succeeded, list<string> $applied, ?int $failedIndex = null,
      ?string $errorCode = null, ?string $message = null, float $timeMs = 0.0)
  ```
- `ReferencingForeignKey`: `__construct(string $name, TableReference $source)`
- `SchemaEditorInterface`:
  ```php
  public function readTableDefinition(TableReference $table): ?TableDefinition;
  /** @throws SchemaChangeRejectedException */
  public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan;
  public function applySchemaPlan(SchemaChangePlan $plan, QueryOptions $options): SchemaApplyResult;
  /** @throws SchemaChangeRejectedException */
  public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan;
  /** @return list<ReferencingForeignKey> */
  public function referencingForeignKeys(TableReference $table): array;
  /** @return array{types: list<string>, defaultExpressions: list<string>, referentialActions: list<string>, indexMethods: list<string>, supportsColumnOrder: bool, supportsAutoIncrement: bool, tableOptions: list<string>} */
  public function schemaEditorInfo(): array;
  ```
- `SchemaChangeRejectedException(string $message, string $reason)`. Its
  reasons:
  - `invalid_definition`
  - `rename_conflict`
  - `unsupported_change`
  - `rebuild_refused`
  - `schema_stale`
  - `preview_mismatch`
  - `referenced_table`
- `DefinitionValidator::validate(TableDefinition $desired, SchemaLimits $limits, int $maxIdentifierLength, string $typePattern): void`
  throws `SchemaChangeRejectedException('…', 'invalid_definition')`. It
  checks:
  - at least one column;
  - names unique (case-insensitive), non-empty, within the maximum length;
  - primary key, index and FK columns exist in `$desired`;
  - `Expression` defaults validated later by the generator's allowlist;
  - `Preserved` defaults allowed only on columns with an `originalName`;
  - the limits.
- `DefinitionValidator::TYPE_BASE`, the shared type grammar:
  `/^[A-Za-z][A-Za-z0-9_ ]*(\(\s*\d+\s*(,\s*\d+\s*)?\))?$/`.
  Each engine extends it: MySQL adds `( unsigned)?( zerofill)?` and
  `enum/set('…'[,'…'])` with `''` escapes; PostgreSQL adds `(\[\])*`.

- [ ] **Step 1: Write failing tests**
  - `test_round_trips_through_array_and_version_is_stable`:
    `fromArray($d->toArray())` equals `$d`, and the two `version()` values
    are identical.
  - `test_version_changes_when_a_column_changes`
  - `test_rejects_a_table_without_columns` → message
    `A table needs at least one column.`
  - `test_rejects_duplicate_column_names_case_insensitively`
  - `test_rejects_index_on_unknown_column`
  - `test_rejects_preserved_default_on_new_column`
  - `test_type_grammar`: accepts `varchar(255)`, `numeric(10, 2)` and
    `double precision`. Rejects `int; drop table x`, `varchar(255)--` and
    `text)`.
- [ ] **Step 2:** Run
  `php vendor/bin/phpunit tests/Unit/Database/Schema`. Expected: FAIL,
  classes missing.
- [ ] **Step 3:** Implement the files listed above.
- [ ] **Step 4:** Run the same command. Expected: PASS. Run Larastan on
  `app/Data/Database/Schema app/Services/Database/Schema`. Expected: no
  errors.

### Task 2: Engine-agnostic diff and warnings

**Files:**
- Create: `app/Services/Database/Schema/TableDiff.php`,
  `TableChanges.php`, `WarningRules.php`
- Test: `tests/Unit/Database/Schema/TableDiffTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `TableDiff::compare(?TableDefinition $current, TableDefinition $desired): TableChanges`.
    It throws `SchemaChangeRejectedException` for `rename_conflict`,
    `invalid_definition`, and locked objects that were edited.
  - `TableChanges`, all readonly public properties:
    - `bool $create`
    - `?string $renameTableTo`
    - `list<ColumnDefinition> $addedColumns`
    - `list<ColumnDefinition> $droppedColumns`, which are the *current*
      definitions
    - `list<array{from: ColumnDefinition, to: ColumnDefinition}> $changedColumns`.
      A pair appears when anything differs, the name included.
    - `bool $orderChanged`
    - `list<string> $finalOrder`
    - `?array{from: list<string>, to: list<string>} $primaryKey`. Null when
      unchanged.
    - `list<IndexDefinition> $addedIndexes`, `$droppedIndexes`
    - `list<array{from: IndexDefinition, to: IndexDefinition}> $renamedIndexes`.
      Only the name changed.
    - `list<ForeignKeyDefinition> $addedForeignKeys`, `$droppedForeignKeys`
    - `?array{from: TableOptions, to: TableOptions} $options`
    - `isEmpty(): bool`
  - Matching is by `originalName`. An index or FK whose definition changed is
    a drop plus an add, because no engine alters these in place.
  - `WarningRules::for(TableChanges $c, callable $typeFamily): list<SchemaWarning>`.
    `$typeFamily(string $type): string` returns one of `int`, `decimal`,
    `float`, `text`, `binary`, `datetime`, `bool`, `json` or `other`.
    It gives these warnings, each with its exact code:

    | Code | When | Destructive |
    |---|---|---|
    | `drop_column` | a column is dropped | yes |
    | `drop_index` | an index is dropped | no |
    | `drop_foreign_key` | a foreign key is dropped | no |
    | `drop_primary_key` | the primary key is dropped | yes |
    | `narrow_type` | the length, precision or scale gets smaller | yes |
    | `type_family` | the type family changes | yes |
    | `not_null` | nullable becomes NOT NULL | no |

    The `not_null` message is "Existing NULL values in “x” will make this
    fail or be converted, depending on the engine."
- Locked objects (`lockReason !== null`) may be dropped, or kept
  byte-identical. Any other edit is refused with `invalid_definition`
  "“x” cannot be edited here: <lockReason>".

- [ ] **Step 1: Write failing tests**
  - `test_rename_is_detected_by_original_name_not_drop_add`
  - `test_rename_and_retype_is_one_changed_pair` (Review Focus 1)
  - `test_swapping_two_column_names_is_a_rename_conflict`. Expected
    exception reason `rename_conflict`, message containing
    `Save the renames in two steps`.
  - `test_renaming_onto_a_dropped_columns_name_is_a_rename_conflict`
  - `test_index_on_a_dropped_column_is_rejected` and
    `test_index_on_a_renamed_column_uses_the_new_name` (Review Focus 4)
  - `test_changed_index_definition_is_drop_plus_add`
  - `test_editing_a_locked_index_is_rejected_but_dropping_it_is_allowed`
  - `test_create_when_current_is_null`
  - `test_no_changes_is_empty`
  - One test per warning code above, each asserting its `destructive` flag.
- [ ] **Step 2:** Run `php vendor/bin/phpunit --filter TableDiffTest`.
  Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the same command. Expected: PASS.

### Task 3: MySQL/MariaDB generator

**Files:**
- Create: `app/Drivers/MySQL/MySqlSchemaGenerator.php`
- Test: `tests/Unit/Database/Schema/MySqlSchemaGeneratorTest.php`

**Interfaces:**
- Consumes: `TableChanges`, `WarningRules`, `DefinitionValidator`.
- Produces:
  - `new MySqlSchemaGenerator(Closure $quote, Closure $literal, bool $isMariaDb, string $serverVersion)`
  - `plan(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan`
  - `action(TableReference $t, TableAction $a, ?string $newName, bool $cascade): SchemaChangePlan`
  - `typeFamily(string $type): string`
  - `TYPES` (dropdown list) and `DEFAULT_EXPRESSIONS`:
    - `CURRENT_TIMESTAMP`, `CURRENT_TIMESTAMP(n)` (n = 0–6),
      `CURRENT_DATE`, `NULL`;
    - numeric literals;
    - `true` and `false`.
- **The single ALTER statement.** Everything except a table rename goes into
  one `ALTER TABLE <q> <clause>, <clause>…`.
  - **Clause order:**
    1. `DROP FOREIGN KEY`
    2. `DROP INDEX` and `DROP PRIMARY KEY`
    3. `DROP COLUMN`
    4. `CHANGE COLUMN old new <full spec> [FIRST|AFTER x]`
    5. `ADD COLUMN … [FIRST|AFTER x]`
    6. `ADD PRIMARY KEY`
    7. `ADD [UNIQUE] INDEX … [USING m]`
    8. `RENAME INDEX`. On MariaDB below 10.5, and on MySQL below 5.7, this is
       a drop plus an add instead.
    9. `ADD CONSTRAINT … FOREIGN KEY`
    10. table options: `ENGINE=`, `DEFAULT CHARSET=`, `COLLATE=`, `COMMENT=`.
  - **The full column spec:**
    `<type> [CHARACTER SET c] [COLLATE c] [NOT] NULL [DEFAULT …] [ON UPDATE …] [AUTO_INCREMENT] [COMMENT '…']`.
    It always restates the charset, collation and `ON UPDATE` from the
    definition (spec call 1).
  - **Rename** is a separate `RENAME TABLE a TO b`, run last.
- **Atomicity:** `atomic = count(statements) === 1`. When the plan is not
  atomic, add the warning `non_atomic` (not destructive): "This change runs
  as N statements and cannot be rolled back if one fails."
- **Truncate** with `$cascade`: `unsupported_change` ("MySQL cannot truncate
  with cascade."). Drop: `DROP TABLE <q>`.

- [ ] **Step 1: Write failing tests.** Use a quote closure that matches the
  driver's backtick quoting.
  - `test_rename_and_widen_is_one_change_clause`: the exact SQL is
    `` ALTER TABLE `db`.`t` CHANGE COLUMN `email` `email_address` varchar(255) NOT NULL ``,
    and `atomic` is true.
  - `test_change_restates_charset_collation_and_on_update`
  - `test_identifiers_with_backticks_are_doubled` (Review Focus 2)
  - `test_clause_order`, asserting the order of the ten clause kinds.
  - `test_table_rename_is_last_and_plan_is_not_atomic_with_warning`
  - `test_create_table_with_pk_indexes_fk_and_options`
  - `test_expression_default_outside_allowlist_is_rejected`
  - `test_enum_type_with_quote_escape_passes_grammar`
  - `test_rename_index_falls_back_on_mariadb_10_1`
- [ ] **Step 2:** Run `--filter MySqlSchemaGeneratorTest`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the same command. Expected: PASS.

### Task 4: PostgreSQL generator

**Files:**
- Create: `app/Drivers/PostgreSQL/PostgreSqlSchemaGenerator.php`
- Test: `tests/Unit/Database/Schema/PostgreSqlSchemaGeneratorTest.php`

**Interfaces:**
- Produces: `new PostgreSqlSchemaGenerator(Closure $quote, Closure $literal, int $serverVersionNum)`,
  with the same public methods as Task 3.
- **Default expression allowlist:**
  - `now()`, `CURRENT_TIMESTAMP`, `CURRENT_DATE`, `gen_random_uuid()`
    (on servers 13+), `NULL`;
  - numeric literals; `true` and `false`.
- **Statements:** always atomic (one transaction). Their order:
  1. drop FKs;
  2. drop constraints and indexes;
  3. drop columns;
  4. renames, using `RENAME COLUMN`;
  5. `ALTER COLUMN … TYPE t USING "c"::t`. This adds the `type_conversion`
     warning (not destructive): "Existing values are converted; if any row
     fails, nothing is changed.";
  6. `SET/DROP NOT NULL` and `SET/DROP DEFAULT`;
  7. identity:
     - `ADD GENERATED BY DEFAULT AS IDENTITY` and `DROP IDENTITY IF EXISTS`
       need 10+. On older servers, auto-increment changes are refused with
       `unsupported_change`;
     - turning AI off on a `serial` column is `DROP DEFAULT`, with the
       warning `sequence_kept`;
  8. add columns;
  9. the primary key;
  10. uniques and indexes:
      - a new unique is `ADD CONSTRAINT … UNIQUE`;
      - a new non-unique index is `CREATE INDEX … USING m`;
      - existing objects are dropped with `DROP CONSTRAINT` when
        `constraint` is true, else with `DROP INDEX`;
  11. add FKs;
  12. `COMMENT ON TABLE` and `COMMENT ON COLUMN`;
  13. table rename.
- **Column order** cannot change: `orderChanged` gives
  `unsupported_change` "PostgreSQL cannot reorder columns."
- **Dropping a referenced constraint** is refused with `unsupported_change`.
  Before calling the generator, the driver passes the incoming FKs through a
  `?list<ReferencingForeignKey> $referencing` parameter on `plan()`. The
  message names the dependent foreign key (spec call 2).
- **Truncate:** `TRUNCATE TABLE q [CASCADE]`. **Drop:** `DROP TABLE q`, never
  CASCADE.

- [ ] **Step 1: Write failing tests**
  - `test_type_change_uses_using_cast_and_warns`
  - `test_new_unique_is_a_constraint_and_existing_unique_index_drops_as_index`
  - `test_dropping_unique_constraint_referenced_by_fk_is_refused_naming_fk`
  - `test_identity_toggle_on_pg10_and_refused_on_pg96`
  - `test_serial_ai_off_drops_default_and_warns_sequence_kept`
  - `test_reorder_is_unsupported`
  - `test_double_quotes_in_identifiers_are_doubled`
  - `test_create_table_with_comments_emits_comment_on_statements`
- [ ] **Step 2:** Run the tests. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the tests. Expected: PASS.

### Task 5: SQLite generator, including the rebuild

**Files:**
- Create: `app/Drivers/SQLite/SqliteSchemaGenerator.php`
- Test: `tests/Unit/Database/Schema/SqliteSchemaGeneratorTest.php`

**Interfaces:**
- Produces:
  - `new SqliteSchemaGenerator(Closure $quote, Closure $literal, string $sqliteVersion)`
  - `plan(?TableDefinition $current, TableDefinition $desired, list<string> $triggerSql = []): SchemaChangePlan`
  - `action(...)`
- **Default expression allowlist:** `CURRENT_TIMESTAMP`, `CURRENT_DATE`,
  `CURRENT_TIME`, `NULL`, numeric literals.
- **ALTER is enough** when the changes are only these: table rename, column
  renames, added nullable columns (or added columns with a constant default),
  dropped columns (3.35+, and not part of the PK or an index or FK), and
  added or dropped indexes. In that case emit those statements only.
- **Anything else is a rebuild** (`rebuild = true`, warning `rebuild`):
  1. `PRAGMA foreign_keys=OFF` and `PRAGMA legacy_alter_table=ON`, both
     outside the transaction. The driver runs the PRAGMA lines
     (`isPragma()` prefix) before `BEGIN` and after `COMMIT`.
  2. `CREATE TABLE "__dbstudio_new_<t>" (…)`
  3. `INSERT INTO new (shared cols) SELECT shared cols FROM old`
  4. `DROP TABLE old`
  5. `ALTER TABLE new RENAME TO old`
  6. recreate the indexes, locked ones from their `definition`
  7. recreate the triggers from `$triggerSql`
  8. `PRAGMA foreign_key_check`
  9. restore the pragmas.
- **Rebuild refused** (`rebuild_refused`) when `current->originalSql`
  matches CHECK (case-insensitive, outside quoted identifiers), `GENERATED`,
  `AS (`, or `WITHOUT ROWID`. The message lists what was found.
- **Truncate** is `DELETE FROM q`. Cascade gives `unsupported_change`.

- [ ] **Step 1: Write failing tests**
  - `test_add_and_rename_columns_use_alter_without_rebuild`
  - `test_type_change_rebuilds_and_copies_shared_columns`
  - `test_rebuild_recreates_indexes_and_triggers` (spec anti-goal)
  - `test_rebuild_refused_for_check_constraint_and_without_rowid`
  - `test_drop_column_in_index_needs_rebuild`
  - `test_quotes_in_identifiers`
- [ ] **Step 2:** Run the tests. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the tests. Expected: PASS.

### Task 6: Drivers read definitions and apply plans

**Files:**
- Modify: `app/Drivers/Pdo/AbstractPdoDriver.php`
  - implement `SchemaEditorInterface` (`applySchemaPlan` shared);
  - add `abstract protected function schemaGenerator(): object` only if
    useful. Otherwise each driver implements `planTableChange` and
    `planTableAction` by delegating to its generator.
- Modify: `MySqlDriver.php`, `PostgreSqlDriver.php`, `SqliteDriver.php`:
  - `readTableDefinition`, `referencingForeignKeys` and `schemaEditorInfo`;
  - `DriverFeature::SchemaEditing` in `capabilities()`.
- Test: `tests/Integration/Drivers/DriverIntegrationTestCase.php` (shared
  tests), plus `MySqlFamilyIntegrationTestCase.php`,
  `PostgreSqlDriverTest.php` and `SqliteDriverTest.php`.

**Interfaces:**
- **`applySchemaPlan` semantics:**
  - **Atomic plans (PG, SQLite):** `beginTransaction()`, run each statement,
    then commit. On any failure, roll back and return
    `succeeded=false, applied=[], failedIndex=i`. On a `Throwable`, roll back,
    swallow any rollback error, and rethrow, as in Phase 5's
    `TableDataService::run`.
  - **MySQL:** run in order and stop at the first failure. Return
    `applied` (the statements already run), `failedIndex`, and the sanitized
    message.
  - **SQLite PRAGMA lines** run outside the transaction. The restore PRAGMAs
    always run, in a `finally` block.
- **`readTableDefinition`** builds `lockReason` for each object:
  - generated columns: "Generated column";
  - expression indexes and prefix-length indexes (MySQL `SUB_PART`):
    "Expression or prefix index";
  - partial indexes (PG): "Partial index".
- **What each engine reads:**
  - **MySQL:**
    - `COLUMN_TYPE`, and the `EXTRA` text for `on update …` from
      information_schema;
    - `CHARACTER_SET_NAME`;
    - `TABLES.ENGINE` / `TABLE_COLLATION` / `TABLE_COMMENT`.
  - **PostgreSQL:**
    - `format_type()`;
    - `pg_get_expr` for defaults;
    - `attidentity` (on 10+) and the serial default for auto-increment;
    - `pg_constraint` to tell unique constraints from unique indexes;
    - `obj_description` for comments.
  - **SQLite:**
    - `sqlite_master.sql`, which goes into `originalSql`;
    - `PRAGMA table_xinfo`, `index_list`, `index_info` and
      `foreign_key_list`;
    - trigger SQL from `sqlite_master`, for the rebuild.
- **Version stability:** reading the same table twice gives the same
  `version()`. Every list must be in a stable order.

- [ ] **Step 1: Write failing shared integration tests** (they run on
  MariaDB, PG and SQLite):
  - `test_reads_a_table_definition_with_a_stable_version`
  - `test_add_rename_retype_column_and_data_survives`. Insert 3 rows, rename
    `name` to `full_name` and widen it, then assert that the 3 values are
    unchanged.
  - `test_add_and_drop_index_and_foreign_key`
  - `test_create_then_drop_table`
  - `test_hostile_identifier_round_trips` (Review Focus 2). Use a table named
    `` it "q`'x; ü ``.
  - `test_failed_plan_reports_failed_index`. On PG and SQLite, assert the
    table is unchanged. On MariaDB, assert that `applied` lists what ran.
  - `test_referencing_foreign_keys_lists_incoming`
- [ ] **Step 2: Write the engine-specific tests**
  - MariaDB: `test_on_update_and_collation_survive_a_column_rename`
  - PG: `test_unique_constraint_vs_index_drop` and
    `test_text_to_int_conversion_rolls_back_on_bad_row`
  - SQLite: `test_rebuild_keeps_indexes_triggers_and_rows` and
    `test_rebuild_refused_with_check_constraint`
- [ ] **Step 3:** Run
  `php -d extension=pdo_pgsql vendor/bin/phpunit tests/Integration/Drivers`.
  Expected: FAIL.
- [ ] **Step 4:** Implement.
- [ ] **Step 5:** Run the same command. Expected: PASS on MariaDB, PG and
  SQLite. MySQL 8 is skipped as before.

### Task 7: Service, HTTP API, audit and cache

**Files:**
- Create: `SchemaManagementService.php`, `TableDefinitionRequest.php`,
  `TableActionRequest.php`, `SchemaController.php`, `SchemaPresenter.php`
- Modify: `routes/api.php`, `bootstrap/app.php`,
  `tests/Fixtures/Drivers/FakeDriver.php`, `.env.example`
- Test: `tests/Feature/Schema/SchemaApiTest.php`

**Interfaces:**
- **Routes**, inside `connections/{connection}`, all with
  `throttle:database-schema`:
  - `GET schema/table` → `api.schema.table`. Query:
    `database, schema?, table`.
  - `POST schema/table/preview` → `api.schema.preview`. Body: `database,
    schema?, table?` (`table` is null for create), `definition`,
    `baseVersion?`.
  - `POST schema/table/apply` → `api.schema.apply`. The preview body plus
    `planHash`.
  - `POST schema/table/action` → `api.schema.action`. Body: `database,
    schema?, table, action (rename|truncate|drop), newName?, cascade?,
    confirmName?, dryRun?`.
- **Service methods:**
  - `definition(User, ConnectionProfile, TableReference): array{definition: TableDefinition, version: string, info: array, referencedBy: list<ReferencingForeignKey>}`
  - `preview(User, ConnectionProfile, ?TableReference $existing, TableReference $target, TableDefinition $desired, ?string $baseVersion): SchemaChangePlan`
  - `apply(...same, string $planHash): SchemaApplyResult`
  - `action(User, ConnectionProfile, TableReference, TableAction, ?string $newName, bool $cascade, ?string $confirmName, bool $dryRun): SchemaChangePlan|SchemaApplyResult`
- **Rules:**
  - Reuse `ensureConnected` and per-database driver selection from
    `TableDataService` (copy the small `driver()` helper).
  - **Stale definition:** when the live `version()` differs from
    `baseVersion`, throw `schema_stale`, with the message "The table was
    changed since you opened it. Reload the structure and make your changes
    again."
  - **Preview mismatch:** when `plan->hash() !== planHash`, throw
    `preview_mismatch`.
  - **Drop:**
    - `confirmName` must equal the table name exactly, else
      `invalid_definition`;
    - a non-empty `referencingForeignKeys()` gives `referenced_table`,
      listing "<schema.>table.constraint" (spec call 4).
  - **Truncate:** refused with `referenced_table` when the table is
    referenced and `cascade` is false.
  - **Audit:** after every apply and every non-dry action, call
    `audit->record('schema.change', $user, [...])` with:
    - `connection_id`, `database`, `schema`, `table`
    - `action`: `create`, `alter`, `rename`, `truncate` or `drop`
    - `status`
    - `statements`: the count
    - `sql`: the statements joined by `";\n"`
    - `failed_index`
    - `duration_ms`
  - **Cache:** after any apply that ran at least one statement, call
    `MetadataCache::flush($user->id, $profile->id)`.
- **Response codes:**
  - a failed apply returns 422 `{error: {code, message, details: {applied, failedIndex}}}`;
  - a success returns `{data: {applied, timeMs, definition?, version?}}`,
    re-read after the apply.
- **Limiter:** add `RateLimiter::for('database-schema', …)` next to
  `database-data` in `bootstrap/app.php`. It uses
  `config('database-connections.schema.requests_per_minute')`.

- [ ] **Step 1: Write failing feature tests.** Use `FakeDriver`, scripting
  definitions, plans and results.
  - `test_reading_needs_use_permission_only`
  - `test_preview_and_apply_need_schema_modify`: a Developer gets 403, a
    DatabaseAdministrator gets 200.
  - `test_cannot_touch_another_users_connection` (404, as in earlier phases)
  - `test_stale_base_version_is_409_schema_stale`
  - `test_plan_hash_mismatch_is_409_preview_mismatch`
  - `test_failed_apply_returns_applied_statements_and_failed_index`
  - `test_drop_requires_exact_confirm_name`
  - `test_drop_refused_when_referenced_lists_referencing_fks`
  - `test_audit_entry_written_without_credentials`: assert the context keys,
    and that no password appears.
  - `test_metadata_cache_is_flushed_after_apply`
  - `test_validation_rejects_control_characters_and_oversized_lists`
- [ ] **Step 2:** Run `--filter SchemaApiTest`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the same command, then the whole backend suite, Pint
  (the listed paths) and Larastan. Expected: all green.
- [ ] **Step 5:** Add a real-engine API test in
  `tests/Integration/Schema/SchemaApiIntegrationTest.php`, using the
  DatabaseAdministrator role as in Phase 5. It runs create → alter → rename →
  drop on MariaDB, PG and SQLite.

### Task 8: Frontend designer state

**Files:**
- Create: `resources/js/types/schema.ts`, `resources/js/services/schema.ts`
- Create: `resources/js/composables/useTableDesigner.ts` and its spec
- Modify: `resources/js/utils/routes.ts`, adding `schemaTable`,
  `schemaPreview`, `schemaApply` and `schemaAction`

**Interfaces:**
- **Types:** `TableDefinition`, `ColumnDefinition`, `IndexDefinition`,
  `ForeignKeyDefinition`, `TableOptions`, `SchemaWarning`, `SchemaPlan`
  (`{statements, warnings, atomic, rebuild, hash}`) and `SchemaEditorInfo`.
  The fields mirror `toArray()` in camelCase.
- **`schemaApi`:**
  - `definition(id, location)`
  - `preview(id, req)`
  - `apply(id, req & {planHash})`
  - `action(id, req)`
  - Apply and action use `{ timeout: 0 }`.
- **`useTableDesigner(initial: TableDefinition | null, info: SchemaEditorInfo)`**
  returns:
  - `model` (reactive), `dirty` (computed)
  - `addColumn()`, `removeColumn(i)`, `moveColumn(i, delta)`
  - `togglePrimaryKey(name)`
  - `addIndex()`, `removeIndex(i)`, `addForeignKey()`, `removeForeignKey(i)`
  - `rename(kind, i, newName)`. It also updates the name inside the PK,
    index and FK column lists.
  - `reset(definition)`
  - `problems` (computed `string[]`)
  - `toDesired(): TableDefinition`
  - Removing a column also removes it from the PK, indexes and FKs. When
    that leaves an index or FK with no columns, the object is removed too.

- [ ] **Step 1: Write failing specs**
  - `dirty is false after reset and true after an edit`
  - `renaming a column keeps originalName and updates pk/index/fk references`
  - `removing a column cascades to empty indexes and foreign keys`
  - `new columns have originalName null`
  - `problems flags duplicate names and zero columns`
  - `locked columns cannot be edited except removed`
- [ ] **Step 2:** Run `npx vitest run resources/js/composables/useTableDesigner.spec.ts`.
  Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the same command. Expected: PASS. Run `npx vue-tsc --noEmit`.
  Expected: clean.

### Task 9: Designer UI in the Structure tab, and the New Table tab

**Files:**
- Create: the `components/designer/*.vue` files and
  `components/workspace/tabs/NewTableTab.vue`
- Modify: `StructureTab.vue`, `types/workspace.ts` (`'new-table'`),
  `tabRegistry.ts`, `useObjectTabs.ts`
- Test: `components/designer/TableDesigner.spec.ts`; extend
  `StructureTab.spec.ts`

**Interfaces:**
- `TableDesigner.vue`:
  - **Props:** `connectionId`, `location` (`TableLocation`, with
    `table: null` for create), `definition: TableDefinition | null`,
    `version: string | null`, `info`.
  - **Emits:** `saved(newLocation)`.
  - **Layout:** the tabs Columns, Indexes, Foreign Keys and Options; the
    toolbar Preview SQL, Save and Revert. The layout is in the spec.
  - **Editors:** plain `<table>` rows with inputs. The type input uses a
    `<datalist>` from `info.types`. Locked rows show a lock icon with
    `title=lockReason`.
- **Save flow:**
  1. `preview` opens `SchemaReviewDialog`, which shows the statements,
     warnings and a non-atomic or rebuild banner. When any warning is
     destructive, an "I understand" checkbox is required.
  2. Confirm calls `apply` with `planHash`.
  3. On a 409 `schema_stale`, show a banner with a Reload button.
  4. On a 422 failure, show the failed statement number and list the
     applied statements.
- **Guards:** register a close guard with `setCloseGuard` and a
  beforeunload handler while `dirty` is true, as `TableDataTab` does.
- **`StructureTab`:** renders `TableDesigner` when
  `auth.permissions.includes('schema.modify') && objectKind === 'table'`.
  Otherwise it keeps the current read-only view.
- **`NewTableTab`:** after `saved`, closes itself with `force` and calls
  `openStructure` for the new table.

- [ ] **Step 1: Write failing specs** (mock `schemaApi`)
  - `read-only users see the existing structure view`
  - `save previews then applies with the plan hash`
  - `destructive warnings require acknowledgement before apply`
  - `stale 409 shows reload banner and keeps edits`
  - `failure lists applied statements and failed index`
  - `close guard is registered while dirty`
- [ ] **Step 2:** Run the specs. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the specs, then all of Vitest and vue-tsc. Expected:
  PASS and clean.

### Task 10: Explorer table actions

**Files:**
- Create: `components/dialogs/TableActionDialog.vue` and its spec
- Modify: `components/explorer/ExplorerPanel.vue`

**Interfaces:**
- **Menu items:**
  - **"New Table…":** on database nodes of engines without schemas, and on
    schema nodes on PostgreSQL. It calls `openNewTable(location)`.
  - **"Rename…", "Truncate…" and "Drop…":** on `table` object nodes.
  - **Availability:** each item is `unavailable` with the hint "Requires the
    Modify schemas permission" when the user lacks `schema.modify`, following
    the existing `manageHint` pattern.
- **`TableActionDialog`:**
  - **Props:** `action`, `connectionId`, `location`.
  - **On open:** it calls `action` with `dryRun: true` and shows the SQL.
  - **Rename:** a new-name input.
  - **Truncate:** a cascade checkbox, only when the engine is PG.
  - **Drop:** an input that must equal the table name before the Drop button
    is enabled. The dialog shows any `referenced_table` error verbatim.
  - **On success:** refreshes the parent explorer node, and closes the open
    tabs of a dropped or renamed table with `force`.

- [ ] **Step 1: Write failing specs**
  - `drop button disabled until the exact name is typed`
  - `shows the dry-run SQL`
  - `referenced table error is shown and nothing is closed`
  - `rename refreshes the node and closes old tabs`
- [ ] **Step 2:** Run the specs. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the specs. Expected: PASS.

### Task 11: Docs, full verification and browser check

**Files:**
- Create: `docs/phase-6a-table-designer.md`. It covers:
  - the endpoints, permissions and per-engine behaviour;
  - the limitations: MySQL 8 unverified, the MySQL non-atomic cases, the
    SQLite rebuild refusals, no PG column reordering, PG identity needs 10+,
    no DROP CASCADE.
- Modify: `README.md` (status), `WelcomeTab.vue` (6A done),
  `.env.example` (`DB_CONNECTIONS_SCHEMA_*`).

- [ ] **Step 1:** Run every check from Global Constraints. Expected: all
  green, with the counts recorded.
- [ ] **Step 2: Browser check** in the built-in browser, against the dev
  server, on scratch databases `dbstudio_it_ui_schema` on MariaDB and PG and
  a scratch SQLite file. Check:
  - create a table;
  - add, rename, retype and reorder columns;
  - add an index and a foreign key;
  - the destructive warning flow;
  - a stale 409, by altering the table from a Query tab in between;
  - rename, truncate and drop, including drop refused while the table is
    referenced.
  Confirm each result in the database. Drop the scratch databases
  afterwards.
- [ ] **Step 3:** Confirm `git status` shows no stray changes to excluded
  config files. Leave everything uncommitted for the user.
