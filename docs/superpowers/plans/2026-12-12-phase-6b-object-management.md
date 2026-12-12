# Phase 6B Object Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Users with `schema.modify` can create, edit, rename and drop views,
materialized views, procedures, functions and triggers as SQL; run routines
(with `sql.execute`); enable/disable PG triggers; refresh PG materialized
views; and analyze/optimize/vacuum tables. MySQL/MariaDB, PostgreSQL, SQLite.

**Architecture:**
- **Editing is SQL-first.** The client sends the edited object's full
  `CREATE` statement plus the `version` hash of the definition it loaded.
- **Check:** `CreateStatementParser` (a lexer over the dialect's tokens, built
  on `SqlSplitter`) proves the text is one `CREATE` of the edited kind and
  name. The database then verifies the result (catalog read-back inside the
  transaction where the engine allows).
- **Planners:** a pure per-engine planner turns (current definition, new
  statement, parsed head) into an `ObjectSavePlan`: statements, warnings,
  atomicity, MySQL restore statements, the PG conditional old-overload drop.
- **Driver** (`ObjectEditorInterface`, new trait per engine): reads
  definitions, applies plans (transaction, verification, MySQL restore),
  reads routine parameters, runs routines, runs maintenance.
- **Service and controller:** `ObjectManagementService` handles permissions
  (incl. the matview `sql.execute` rule), stale/plan-hash checks, audit, cache
  flush. `ObjectController` stays thin.
- **Frontend:** the read-only DefinitionTab becomes an editable object tab
  (Monaco, Preview, Save, Run panel); new-object tab; explorer menus for
  new/rename/drop/enable/disable/refresh/maintenance.

**Tech Stack:** Laravel 12 / PHP 8.2, PDO drivers, PHPUnit 11, Larastan
level 8, Vue 3 + TS, Pinia, Tailwind v4, Monaco, Vitest.

**Spec:** `docs/superpowers/specs/2026-12-12-phase-6b-object-management-design.md`.
Read it first. "Calls made after the builder review" is binding.

## Global Constraints

- **Never commit unless the user asks.** Every "Commit" step means "leave the
  changes uncommitted". Never use `git stash`.
- **Branch:** `phase6b-object-management`.
- **PHP:** `declare(strict_types=1)`, PSR-12, constructor DI; controllers hold
  no engine logic; drivers/planners own all SQL.
- **Identifiers** the server writes (drop, rename, temp names, calls) are
  quoted with the driver's `quoteIdentifier()`. The user's statement is run
  verbatim, never rewritten, except the MySQL temporary-copy name swap at the
  offsets the parser returns.
- **Permissions:** every endpoint `Gate::authorize('use', $connection)`.
  Reading definitions and parameters: as Phase 3 (`structure.view`). Save,
  rename, drop, enable/disable, maintenance: `Permission::ModifySchema`.
  Run routine: `Permission::ExecuteSql`. Save/refresh of a materialized view:
  both.
- **Secrets:** never log or return credentials. Audit via
  `AuditLogger::record()` with scalar context only: kind, name, outcome and
  `sha256` of the statement — never the statement text or routine arguments.
- **Tests:** create/drop only `dbstudio_it_*` databases and files; never edit
  `php.ini` (use `php -d extension=pdo_pgsql`); never print `.env.testing`
  values.
- **Checks before saying any task is done:**
  - `vendor/bin/pint app routes bootstrap/app.php config/database-connections.php tests`
    (never on the whole project);
  - `vendor/bin/phpstan analyse` (level 8): no errors;
  - `php -d extension=pdo_pgsql vendor/bin/phpunit`;
  - `npm run test -- --run`, `npx vue-tsc --noEmit`, `npm run build`.
- **MySQL 8** cannot be tested here: document MySQL paths as verified on
  MariaDB 10.1 only.
- **Errors** are `{error:{code,message}}`. New codes (422 unless noted), added
  to the status map in `bootstrap/app.php` where it lists codes:
  `invalid_statement`, `wrong_object`, `object_exists`, `definer_not_allowed`,
  `unsupported_change`; `schema_stale` and `preview_mismatch` stay 409.

## Review Focus

1. **Statement smuggling:** text like `CREATE VIEW v AS SELECT 1; DROP TABLE t`,
   `/* CREATE VIEW v */ DROP TABLE t`, `CREATE TABLE v (...)`, a MySQL
   executable comment `/*!50001 DROP ... */` before the head, or a second
   statement after a `BEGIN … END` body must be refused before anything runs.
   Test: `CreateStatementParserTest::test_refuses_smuggled_statements` (Task 1).
2. **MySQL save that fails after the DROP:** the original must come back, and
   the response must say whether it did. Test:
   `MariaDbDriverTest::test_failed_trigger_save_restores_the_original` (Task 5).
3. **PG trigger function in use:** editing the body of a function a trigger
   uses (statement `CREATE OR REPLACE FUNCTION`, same arguments) must succeed
   without dropping anything. Test:
   `PostgreSqlDriverTest::test_trigger_function_in_use_is_replaced_in_place` (Task 5).
4. **Unchanged round trip:** loading any object and saving it unchanged must
   succeed on every engine and leave the same definition (including MySQL
   DEFINER and PG schema qualification). Test:
   `ObjectEditingIntegration::test_unchanged_definitions_round_trip` (Task 5).
5. **Permission split:** `schema.modify` without `sql.execute` can save a
   view but not run a routine, not save or refresh a materialized view.
   Test: `ObjectApiTest::test_materialized_view_and_run_need_sql_execute` (Task 7).

---

## File Structure

**Backend (new):**
- `app/Support/Sql/CreateStatementParser.php`, `app/Support/Sql/CreateStatementHead.php`
- `app/Data/Database/Objects/ObjectReference.php`, `ObjectSavePlan.php`,
  `ObjectApplyResult.php`, `RoutineParameter.php`, `RoutineRunResult.php`
- `app/Enums/ObjectAction.php`, `app/Enums/MaintenanceAction.php`
- `app/Contracts/Database/ObjectEditorInterface.php`
- `app/Services/Database/Objects/ObjectPlanner.php` (abstract),
  `app/Drivers/PostgreSQL/PostgreSqlObjectPlanner.php`,
  `app/Drivers/MySQL/MySqlObjectPlanner.php`,
  `app/Drivers/SQLite/SqliteObjectPlanner.php`
- `app/Drivers/PostgreSQL/PostgreSqlObjectEditing.php`,
  `app/Drivers/MySQL/MySqlObjectEditing.php`,
  `app/Drivers/SQLite/SqliteObjectEditing.php` (traits)
- `app/Services/Database/ObjectManagementService.php`
- `app/Http/Controllers/Api/ObjectController.php`,
  `app/Http/Presenters/ObjectPresenter.php`,
  `app/Http/Requests/Objects/{ObjectLocationRequest,ObjectSaveRequest,ObjectActionRequest,MaintenanceRequest,RoutineRunRequest}.php`

**Backend (modified):** `DriverFeature` (+`ObjectEditing`), the three drivers
(`implements ObjectEditorInterface`, `use …ObjectEditing`), `AbstractPdoDriver`
(shared `applyObjectPlan`), `routes/api.php`, `bootstrap/app.php`,
`tests/Fixtures/Drivers/FakeDriver.php`.

**Frontend (new):** `resources/js/types/objects.ts`,
`resources/js/services/objects.ts`, `resources/js/composables/useObjectEditor.ts`,
`resources/js/utils/objectTemplates.ts`,
`resources/js/components/objects/{ObjectEditor,RoutineRunPanel,ObjectActionDialog,MaintenanceDialog}.vue`,
`resources/js/components/workspace/tabs/{ObjectTab,NewObjectTab}.vue`.

**Frontend (modified):** `tabRegistry.ts` ('definition' → ObjectTab, new
'new-object'), `types/workspace.ts`, `stores/workspace.ts`,
`useObjectTabs.ts`, `ExplorerPanel.vue`, `WelcomeTab.vue`. `DefinitionTab.vue`
and its spec are deleted (replaced by ObjectTab).

---

### Task 1: Statement head parser

**Files:**
- Create: `app/Support/Sql/CreateStatementHead.php`, `app/Support/Sql/CreateStatementParser.php`
- Test: `tests/Unit/Support/Sql/CreateStatementParserTest.php`

**Interfaces:**
- Produces:
  ```php
  final readonly class CreateStatementHead {
      public function __construct(
          public DatabaseObjectType $kind,   // View, MaterializedView, Procedure, Function, Trigger
          public ?string $qualifier,         // schema (PG) / database (MySQL, SQLite), unquoted; null if absent
          public string $name,               // unquoted
          public int $nameStart, public int $nameEnd, // byte offsets of the whole (qualified) name token(s) in the statement
          public bool $orReplace,
          public ?string $definer,           // MySQL: as written (e.g. "`root`@`localhost`", "CURRENT_USER"), else null
          public ?string $triggerTableQualifier, public ?string $triggerTable, // triggers: ON target, unquoted
      ) {}
  }
  final class CreateStatementParser {
      public function __construct(SqlDialect $dialect) {}
      /** @throws SchemaChangeRejectedException code invalid_statement */
      public function parse(string $sql): CreateStatementHead;
  }
  ```

- [ ] **Step 1: Write the failing tests** (data providers per dialect)

  - `test_reads_kind_and_name`: e.g. MySQL
    ``CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `shop`.`v` AS SELECT 1``
    → View, qualifier `shop`, name `v`, definer ``"`root`@`localhost`"``;
    PG `CREATE OR REPLACE FUNCTION "s x"."f""n"(a int) RETURNS int ...` →
    Function, `s x`, `f"n`, orReplace true; PG `CREATE MATERIALIZED VIEW s.mv AS …`;
    PG `CREATE OR REPLACE RECURSIVE VIEW s.r(n) AS …`; PG `CREATE PROCEDURE`;
    PG `CREATE CONSTRAINT TRIGGER …` → Trigger (accepted, same rules); PG
    `CREATE TRIGGER t BEFORE INSERT ON s.tab FOR EACH ROW EXECUTE FUNCTION s.f()`
    → Trigger `t`, triggerTableQualifier `s`, triggerTable `tab`;
    MySQL `CREATE DEFINER=CURRENT_USER TRIGGER tr BEFORE UPDATE ON t FOR EACH ROW SET NEW.a = 1`;
    SQLite `CREATE TRIGGER "main"."tr" AFTER DELETE ON "t" BEGIN DELETE FROM x; END`;
    comments (`--`, `/* */`) before and inside the head are skipped;
    `nameStart/nameEnd` slice the statement to exactly the name as written
    (assert `substr($sql, $h->nameStart, $h->nameEnd - $h->nameStart)`).
  - `test_refuses_smuggled_statements` (Review Focus 1), each →
    `invalid_statement`: two statements; empty text; `DROP TABLE t`;
    `/* CREATE VIEW v */ DROP TABLE t`; `CREATE TABLE v (a int)`;
    `/*!50001 DROP TABLE t */ CREATE VIEW v AS SELECT 1` (MySQL executable
    comment); `CREATE INDEX …`; PG `CREATE TEMP VIEW …`; SQLite
    `CREATE TEMP TRIGGER …` and `CREATE VIEW IF NOT EXISTS …`; MySQL
    `DELIMITER $$` line; MySQL procedure `… BEGIN SELECT 1; END; SELECT 2`
    (second statement after the compound body).
  - `test_trailing_semicolon_and_whitespace_are_allowed`.

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Support/Sql/CreateStatementParserTest.php`
  Expected: FAIL (class missing).

- [ ] **Step 3: Implement.** Single-statement check: `SqlSplitter::split()` must
  return exactly one statement (it already handles `BEGIN…END` compounds,
  dollar quotes and the dialect's comments). Head: tokenize from the start
  with the dialect's comment/quote rules (reuse `SqlSplitter` helpers; add a
  public `tokens(string $sql, int $limit): list<array{type,text,start,end}>`
  to `SqlSplitter` if needed), refusing a MySQL executable comment anywhere
  in the head. Grammar accepted per dialect is the spec's *Checking the
  statement* list; anything else is `invalid_statement` with a message naming
  what was expected ("Expected CREATE VIEW, PROCEDURE, FUNCTION or TRIGGER").

- [ ] **Step 4: Run the test.** Expected: PASS.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 2: Object data model and driver contract

**Files:**
- Create: `app/Data/Database/Objects/{ObjectReference,ObjectSavePlan,ObjectApplyResult,RoutineParameter,RoutineRunResult}.php`,
  `app/Enums/{ObjectAction,MaintenanceAction}.php`,
  `app/Contracts/Database/ObjectEditorInterface.php`
- Modify: `app/Enums/DriverFeature.php` (+`case ObjectEditing = 'object_editing';`),
  `tests/Fixtures/Drivers/FakeDriver.php`
- Test: `tests/Unit/Database/Objects/ObjectSavePlanTest.php`

**Interfaces:**
- Produces:
  ```php
  final readonly class ObjectReference {
      public function __construct(
          public string $database, public ?string $schema,
          public DatabaseObjectType $kind, public string $name,
          public ?string $table = null,        // triggers
          public ?string $lookupName = null,   // routines: specificName (identifies the PG overload)
      ) {}
      public function withName(string $name): self;
  }
  final readonly class ObjectSavePlan {
      /** @param list<string> $statements @param list<SchemaWarning> $warnings @param list<string> $restore */
      public function __construct(
          public array $statements, public array $warnings, public bool $atomic,
          public string $path,              // 'create' | 'replace' | 'drop_create' | 'copy'
          public array $restore = [],       // MySQL: run when a statement after the DROP fails
          public ?int $dropIndex = null,    // index of the DROP in $statements (restore applies only after it)
          public ?string $dropOldOverload = null, // PG: run after the statements only if a new overload appeared
      ) {}
      public function hash(): string;      // sha256 over all fields above, warnings by code+message
  }
  final readonly class ObjectApplyResult {
      public function __construct(
          public bool $succeeded, public array $applied, public ?int $failedIndex = null,
          public ?string $errorCode = null, public ?string $message = null,
          public ?bool $restored = null,    // null: no restore was needed
          public float $timeMs = 0.0,
      ) {}
      public function status(): string;    // 'succeeded' | 'failed' | 'partial' (as SchemaApplyResult)
  }
  final readonly class RoutineParameter { public function __construct(public int $position, public ?string $name, public string $mode /* IN|OUT|INOUT */, public string $type) {} }
  final readonly class RoutineRunResult { /** @param list<QueryResult> $resultSets @param array<string, ?string> $outValues */ public function __construct(public array $resultSets, public array $outValues, public float $executionTimeMs, public bool $resultSetsOmitted = false) {} }
  enum ObjectAction: string { case Rename = 'rename'; case Drop = 'drop'; case Enable = 'enable'; case Disable = 'disable'; case Refresh = 'refresh'; }
  enum MaintenanceAction: string { case Analyze = 'analyze'; case Optimize = 'optimize'; case Vacuum = 'vacuum'; }

  interface ObjectEditorInterface {
      /** Runnable CREATE statement, or null when missing. @throws DatabaseDriverException */
      public function readObjectDefinition(ObjectReference $object): ?string;
      /** @throws SchemaChangeRejectedException */
      public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, string $statement, CreateStatementHead $head): ObjectSavePlan;
      /** Runs the plan; verifies $target exists with its kind before commit (PG/SQLite) or after (MySQL). */
      public function applyObjectPlan(ObjectSavePlan $plan, ObjectReference $target, QueryOptions $options): ObjectApplyResult;
      /** @throws SchemaChangeRejectedException */
      public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan;
      /** @throws SchemaChangeRejectedException */
      public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan;
      /** @return list<string> engine messages */
      public function runMaintenance(SchemaChangePlan $plan, QueryOptions $options): array;
      /** @return list<RoutineParameter> */
      public function routineParameters(ObjectReference $routine): array;
      /** @param list<?string> $arguments one per IN/INOUT parameter, in order */
      public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult;
      /** @return array{kinds: list<string>, rename: list<string>, triggerToggle: bool, maintenance: list<string>, definerClause: bool} */
      public function objectEditorInfo(): array;
  }
  ```
  `applySchemaPlan` (6A) is reused for actions; `SchemaChangeRejectedException`
  is reused for refusals.

- [ ] **Step 1: Failing test** `ObjectSavePlanTest`: `test_hash_changes_with_any_field`
  (statements, restore, dropOldOverload, path, a warning) and
  `test_apply_result_status` (all applied → succeeded; none → failed; some →
  partial).
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Database/Objects`. Expected: FAIL.
- [ ] **Step 3: Implement** the classes; FakeDriver implements
  `ObjectEditorInterface` with in-memory definitions (array keyed by
  kind/name) so service tests in Task 7 can run; FakeDriver reports
  `ObjectEditing` only when configured to.
- [ ] **Step 4: Run.** Expected: PASS; `vendor/bin/phpstan analyse` clean.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 3: PostgreSQL planner

**Files:**
- Create: `app/Services/Database/Objects/ObjectPlanner.php`, `app/Drivers/PostgreSQL/PostgreSqlObjectPlanner.php`
- Test: `tests/Unit/Database/Objects/PostgreSqlObjectPlannerTest.php`

**Interfaces:**
- Consumes: Task 1 head, Task 2 types.
- Produces:
  ```php
  abstract class ObjectPlanner {
      public function __construct(protected Closure $quote) {} // fn(string): string
      /** Shared checks: head kind == target kind, qualifier matches location, trigger table matches; name differs from existing → 'copy'. @throws SchemaChangeRejectedException wrong_object */
      protected function assertTarget(?ObjectReference $existing, ObjectReference $target, CreateStatementHead $head): void;
      abstract public function planSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, string $statement, CreateStatementHead $head, ?string $existingIdentityArgs): ObjectSavePlan;
      abstract public function planAction(ObjectReference $object, ObjectAction $action, ?string $newName, ?string $identityArgs): SchemaChangePlan;
      abstract public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan;
  }
  ```
  `$target` is the object the statement creates (name from the head);
  `$existing` the edited one (null for new). The driver passes
  `$existingIdentityArgs` = `pg_get_function_identity_arguments` of the
  edited overload.

- [ ] **Step 1: Failing tests:**
  - `test_qualified_name_is_required`: unqualified view/function name, or an
    unqualified trigger `ON` table → `invalid_statement` "Write the name with
    its schema" (call: PG search_path must not decide the schema).
  - `test_or_replace_with_same_name_is_replaced_in_place`: function edit →
    statements `[stmt]`, path `replace`, atomic, `dropOldOverload =
    'DROP FUNCTION "s"."f"(integer)'`, warning code `replace_in_place`.
  - `test_without_or_replace_drops_then_creates`: view edit → `['DROP VIEW "s"."v"', stmt]`, path `drop_create`.
  - `test_materialized_view_always_drop_create` with warning `data_recomputed`.
  - `test_trigger_edit`: `CREATE TRIGGER` → `['DROP TRIGGER "t" ON "s"."tab"', stmt]`;
    `CREATE OR REPLACE TRIGGER` → replace path (PG 14+; no version gate: the engine reports older versions).
  - `test_new_object`: existing null → `[stmt]`, path `create`.
  - `test_name_change_creates_a_copy`: path `copy`, statements `[stmt]`, warning `creates_copy`.
  - `test_wrong_kind_or_schema_is_refused` → `wrong_object`.
  - `test_actions`: rename view `ALTER VIEW "s"."v" RENAME TO "w"`, matview
    `ALTER MATERIALIZED VIEW … RENAME TO …`, function `ALTER FUNCTION "s"."f"(integer) RENAME TO "g"`,
    procedure `ALTER PROCEDURE …`, trigger `ALTER TRIGGER "t" ON "s"."tab" RENAME TO "u"`;
    drop each kind (routines with identity args, triggers `ON` table);
    enable/disable `ALTER TABLE "s"."tab" ENABLE|DISABLE TRIGGER "t"`;
    refresh `REFRESH MATERIALIZED VIEW "s"."mv"`; drop warns destructive.
  - `test_maintenance`: analyze `ANALYZE "s"."t"`, vacuum `VACUUM "s"."t"`
    (plan `atomic=false`), optimize → `unsupported_change`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Unit/Database/Objects/PostgreSqlObjectPlannerTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Paths per spec *PostgreSQL: replace in place when
  possible*. Every plan is atomic except vacuum.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 4: MySQL/MariaDB and SQLite planners

**Files:**
- Create: `app/Drivers/MySQL/MySqlObjectPlanner.php`, `app/Drivers/SQLite/SqliteObjectPlanner.php`
- Test: `tests/Unit/Database/Objects/MySqlObjectPlannerTest.php`, `tests/Unit/Database/Objects/SqliteObjectPlannerTest.php`

**Interfaces:**
- Consumes: Task 3 `ObjectPlanner`.
- Produces: `MySqlObjectPlanner::__construct(Closure $quote, Closure $tempName)`
  (`$tempName()` returns `__dbstudio_tmp_<16 hex>`; injected so tests are
  deterministic); `SqliteObjectPlanner::__construct(Closure $quote)`.

- [ ] **Step 1: Failing tests (MySQL):**
  - `test_view_edit_checks_a_temporary_copy_first`: statements
    `[stmt with name swapped to temp, 'DROP VIEW `db`.`__dbstudio_tmp_x`', 'DROP VIEW `db`.`v`', stmt]`,
    `dropIndex = 2`, `restore = [currentDefinition]`, atomic false, warning `non_atomic`.
    Name swap uses `nameStart/nameEnd`; a qualified name keeps its qualifier.
  - same for procedure and function (`DROP PROCEDURE|FUNCTION`).
  - `test_trigger_edit_has_no_temporary_copy` (call 3): `['DROP TRIGGER `db`.`tr`', stmt]`, `dropIndex 0`, restore set.
  - `test_unqualified_name_is_the_location_database`; a different qualifier → `wrong_object`.
  - `test_new_object_and_copy` (no drop, no restore).
  - `test_actions`: rename view `RENAME TABLE `db`.`v` TO `db`.`w``; rename of
    routines/triggers → `unsupported_change`; drop each kind; enable/disable
    and refresh → `unsupported_change`.
  - `test_maintenance`: `ANALYZE TABLE `db`.`t``, `OPTIMIZE TABLE `db`.`t``, vacuum → `unsupported_change`.
  - `test_definer_allowed` for the pure
    `MySqlObjectPlanner::definerAllowed(?string $definer, string $currentUser, list<string> $grants): bool`:
    null and `CURRENT_USER` → true; `` `app`@`%` `` equal to current `app@%`
    (quotes/case of host normalized) → true; another account with grants
    lacking SUPER/SET_USER_ID/SET_ANY_DEFINER/`ALL PRIVILEGES ON *.*` → false;
    with `GRANT SUPER ON *.*` → true. The driver (Task 5) feeds it
    `SELECT CURRENT_USER()` and `SHOW GRANTS` rows.
- [ ] **Step 2: Failing tests (SQLite):**
  - view/trigger edit `['DROP VIEW "main"."v"', stmt]` atomic; procedures/functions → `unsupported_change`;
  - rename of anything → `unsupported_change`; drop view/trigger;
  - maintenance: `ANALYZE "main"."t"`, `VACUUM` (no table; plan atomic false, warning `whole_database`), optimize → `unsupported_change`.
- [ ] **Step 3: Run** both tests. Expected: FAIL.
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run.** Expected: PASS.
- [ ] **Step 6: Commit** (leave uncommitted).

---

### Task 5: Drivers read definitions and apply object plans

**Files:**
- Create: `app/Drivers/{PostgreSQL/PostgreSqlObjectEditing,MySQL/MySqlObjectEditing,SQLite/SqliteObjectEditing}.php`
- Modify: the three drivers, `app/Drivers/Pdo/AbstractPdoDriver.php`
- Test: `tests/Integration/Drivers/ObjectEditingIntegration.php` (trait used by
  the MariaDB, PostgreSQL and SQLite driver tests), plus engine-specific tests
  in `MariaDbDriverTest`, `PostgreSqlDriverTest`, `SqliteDriverTest`.

**Interfaces:**
- Consumes: Tasks 1–4.
- Produces: the drivers implement `ObjectEditorInterface` (except running and
  parameters, Task 6) and report `DriverFeature::ObjectEditing`.

**Readers** (must round-trip, Review Focus 4):
- PG: run inside a read-only transaction with `SET LOCAL search_path TO pg_catalog`
  so every name comes out schema-qualified. Views:
  `'CREATE OR REPLACE VIEW ' || qualified || ' AS' || E'\n' || pg_get_viewdef(oid, true)`;
  matviews `CREATE MATERIALIZED VIEW … AS …`; routines `pg_get_functiondef(oid)`
  (by specific name → oid); triggers `pg_get_triggerdef(oid, true)`.
- MySQL: `SHOW CREATE VIEW`, `SHOW CREATE PROCEDURE|FUNCTION` (existing reader),
  `SHOW CREATE TRIGGER` (replaces the information_schema rebuild for editing;
  keep DEFINER as returned).
- SQLite: `sqlite_master.sql`.

**Apply** (`AbstractPdoDriver::applyObjectPlan`, engine hooks as in 6A):
- PG/SQLite: one transaction; run statements; PG `dropOldOverload` runs only
  if the number of routines named `$target->name` in the schema grew; then
  read `$target` back (kind must match); commit, else roll back.
- MySQL: statements in order; a failure at index > `dropIndex` runs
  `restore` and sets `restored`; the temporary copy is dropped on any failure
  after it was created (`DROP … IF EXISTS`). After the last statement, read
  `$target` back; missing → failed.
- **MySQL DEFINER (call 1), triggers only:** before running, if `head->definer`
  is set, not `CURRENT_USER`, and differs from `SELECT CURRENT_USER()`
  (compare normalized `user@host`), require `SHOW GRANTS` to contain `SUPER`,
  `ALL PRIVILEGES ON *.*`, `SET_USER_ID` or `SET_ANY_DEFINER`; else refuse
  `definer_not_allowed` before anything runs. (`planObjectSave` receives the
  head, so the trigger check lives in `MySqlObjectEditing::planObjectSave`.)

- [ ] **Step 1: Failing integration tests** (shared trait, each engine with
  its own fixture objects created in `setUp` in the `dbstudio_it_*` database):
  - `test_unchanged_definitions_round_trip` (Review Focus 4): for every kind
    the engine has, read → save unchanged → read; definition equal (PG
    `pg_get_*` output equal, MySQL text equal).
  - `test_create_edit_rename_drop_view`.
  - `test_wrong_kind_is_rolled_back`: PG/SQLite only — a statement whose
    head passes but the read-back fails (force with a planner stub) leaves the
    old view in place.
  - Engine-specific:
    - `MariaDbDriverTest::test_failed_trigger_save_restores_the_original`
      (Review Focus 2): edit a trigger (no temporary copy, so the `DROP`
      runs first) with a body that references an unknown column in `NEW.`,
      which MySQL rejects at `CREATE TRIGGER`; assert failed,
      `restored === true`, and the old trigger exists and still fires.
    - `MariaDbDriverTest::test_view_with_bad_select_fails_before_the_drop`:
      `applied` contains nothing after the temp create; the old view exists.
    - `MariaDbDriverTest::test_trigger_with_another_definer_is_allowed_for_a_privileged_account`
      (the test account is root, which has SUPER; refusal is covered by the
      Task 4 unit test, since tests may not create database accounts).
    - `PostgreSqlDriverTest::test_trigger_function_in_use_is_replaced_in_place`
      (Review Focus 3).
    - `PostgreSqlDriverTest::test_changed_arguments_replace_the_old_overload`
      (only one routine named `f` afterwards).
    - `PostgreSqlDriverTest::test_view_used_by_another_view_without_or_replace_fails_cleanly`.
    - `PostgreSqlDriverTest::test_enable_disable_trigger_and_refresh_matview`.
    - maintenance on each engine: messages non-empty for MySQL, PG vacuum runs
      outside a transaction and succeeds.
- [ ] **Step 2: Run** `php -d extension=pdo_pgsql vendor/bin/phpunit tests/Integration/Drivers`.
  Expected: new tests FAIL.
- [ ] **Step 3: Implement** traits and `applyObjectPlan`; actions reuse
  `applySchemaPlan`; `runMaintenance` runs each statement through
  `executeQuery` outside a transaction and returns MySQL `Msg_type: Msg_text`
  rows / PG and SQLite "done" messages.
- [ ] **Step 4: Run.** Expected: PASS on MariaDB 10.1, PostgreSQL and SQLite.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 6: Routine parameters and running routines

**Files:**
- Modify: the three `*ObjectEditing` traits (SQLite: both methods throw
  `UnsupportedFeatureException`)
- Test: `RoutineRunIntegration` trait used by MariaDB and PG driver tests

**Interfaces:**
- Consumes: Task 2.
- Produces: `routineParameters()`, `runRoutine()`.

Reading parameters: MySQL `information_schema.PARAMETERS` by `SPECIFIC_SCHEMA`
and `SPECIFIC_NAME`, ordered by `ORDINAL_POSITION` (skip position 0, the
return); PG `pg_proc` `proargnames`, `proargmodes` (`i`, `o`, `b`; `v`/`t` →
refuse with `unsupported_change` "variadic/table parameters"),
`format_type` of `proallargtypes` or `proargtypes`.

Calls (values bound as text, NULL as null; never interpolated):
- PG function: `SELECT * FROM "s"."f"($1::<type>, …)`; PG procedure:
  `CALL "s"."p"($1::<type>, …, NULL::<type> for OUT)` — the returned row holds
  OUT/INOUT values.
- MySQL function: ``SELECT `db`.`f`(?, …)``; MySQL procedure: for each OUT/INOUT
  parameter `SET @dbs_p<n> = ?` (INOUT) or `= NULL` (OUT), then
  ``CALL `db`.`p`(?, @dbs_p2, …)`` collecting every rowset with
  `PDOStatement::nextRowset()` (stop at `$maxResultSets`, set
  `resultSetsOmitted`; rows capped at `$maxRows`, `truncated` set), then
  `SELECT @dbs_p2, …` for `outValues` keyed by parameter name.

- [ ] **Step 1: Failing tests:** `test_parameters_are_read_in_order` (IN, OUT,
  INOUT with types); `test_function_returns_its_value`;
  `test_procedure_returns_result_sets_and_out_values` (MySQL: two `SELECT`s in
  the body → two result sets; PG: OUT value in `outValues`);
  `test_arguments_are_bound_not_interpolated` (argument `'); DROP TABLE x; --`
  comes back unchanged from an echo function, table still exists);
  `test_null_argument`.
- [ ] **Step 2: Run** the driver integration tests. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 7: Service, HTTP API, permissions, audit

**Files:**
- Create: `ObjectManagementService`, `ObjectController`, `ObjectPresenter`, the
  five requests
- Modify: `routes/api.php`, `bootstrap/app.php`, `config/database-connections.php`
  (`schema.max_statement_bytes`, default 262144)
- Test: `tests/Feature/Objects/ObjectApiTest.php` (FakeDriver),
  `tests/Integration/Objects/ObjectApiIntegrationTest.php` (SQLite, real HTTP)

**Interfaces:**
- Consumes: Tasks 1–6; 6A `SchemaManagementService` patterns (`open`,
  `editor`, `ensureConnected`, cache flush via `MetadataCache`), `QueryHistoryService::record`.
- Produces routes, all under `/api/connections/{connection}/schema/object`,
  middleware `throttle:database-schema` (run: `throttle:database-query`):

  | Method | Path | Permission | Body / query | Response |
  |---|---|---|---|---|
  | GET | `/` | use | `database, schema?, kind, name?, table?, lookupName?` | `{definition, version, info, parameters}` (name absent: info only) |
  | POST | `/preview` | modify (+execute for matview) | location + `statement`, `baseVersion?` | plan `{statements, warnings, atomic, path, restore, dropOldOverload, planHash}` |
  | POST | `/apply` | same | + `planHash` | `{result:{status, applied, failedIndex, restored, message}, object, definition, version}` |
  | POST | `/action` | modify (+execute for refresh) | location + `action, newName?, confirmName?, dryRun` | plan, or result |
  | POST | `/maintenance` | modify | table location + `action, dryRun` | plan, or `{messages}` |
  | POST | `/run` | execute | routine location + `arguments: list<string\|null>` | Phase 4 query-run JSON (same presenter as `POST /query`) |

  The run response is built as a `ScriptRun`: one `StatementOutcome` per result
  set, plus one for OUT values (columns = parameter names), so the Query tab's
  `QueryResults` renders it unchanged. History records the call text with
  placeholders (`CALL db.p(?, ?)`), never the arguments.

Service rules:
- `version` = `sha256(definition)`; save re-reads and compares
  (`schema_stale` 409; missing `baseVersion` on an existing object →
  `schema_stale`); new object whose name exists → `object_exists`.
- `planHash` re-planned at apply and compared with `hash_equals`
  (`preview_mismatch` 409).
- statement longer than `max_statement_bytes` → `invalid_statement`.
- drop needs `confirmName === name` unless `dryRun` (as the 6A fix).
- audit `object.save|object.action|object.maintenance|object.run` with
  `connection_id, kind, name, status, statement_sha256` (no text, no args).
- metadata cache flushed for the database after any change.

- [ ] **Step 1: Failing feature tests:**
  - `test_read_definition_and_info`; `test_read_only_users_get_definitions_but_cannot_save` (403);
  - `test_preview_and_apply_with_plan_hash`; `test_stale_version_is_409`;
    `test_preview_mismatch_is_409`; `test_new_object_name_taken_is_refused`;
  - `test_invalid_statement_is_refused_before_the_driver_is_called`
    (FakeDriver records calls: none);
  - `test_materialized_view_and_run_need_sql_execute` (Review Focus 5);
  - `test_drop_needs_confirm_name_but_dry_run_does_not`;
  - `test_audit_has_no_statement_text_or_arguments`;
  - `test_run_records_history_with_placeholders`;
  - `test_cannot_use_another_users_connection` (404/403 as existing tests).
- [ ] **Step 2: Failing integration test** (SQLite file under
  `storage/app/sqlite/dbstudio_it_objects.sqlite`): create a view through the
  API, edit it, rename refused (`unsupported_change`), drop it.
- [ ] **Step 3: Run** `php -d extension=pdo_pgsql vendor/bin/phpunit tests/Feature/Objects tests/Integration/Objects`. Expected: FAIL.
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run.** Expected: PASS; Larastan clean.
- [ ] **Step 6: Commit** (leave uncommitted).

---

### Task 8: Frontend object editor

**Files:**
- Create: `types/objects.ts`, `services/objects.ts`, `composables/useObjectEditor.ts`,
  `utils/objectTemplates.ts`, `components/objects/ObjectEditor.vue`,
  `components/workspace/tabs/ObjectTab.vue`, `components/workspace/tabs/NewObjectTab.vue`
- Modify: `tabRegistry.ts`, `types/workspace.ts` (TAB_KINDS + `'new-object'`),
  `stores/workspace.ts` (title `'New Object'`), `useObjectTabs.ts`
- Delete: `components/workspace/tabs/DefinitionTab.vue`, `DefinitionTab.spec.ts`
- Test: `composables/useObjectEditor.spec.ts`, `components/objects/ObjectEditor.spec.ts`,
  `utils/objectTemplates.spec.ts`

**Interfaces:**
- Consumes: Task 7 API; 6A `SchemaReviewDialog` (props `plan, mode, applying,
  title`; extend `plan` type to accept `ObjectPlan` and show `restore` /
  `dropOldOverload` lines with "only if needed" labels); `loadMonaco()` from
  `editor/useMonaco.ts`; `workspace.setCloseGuard`; `layout.requestExplorerReload`.
- Produces:
  ```ts
  export type ObjectKind = 'view' | 'materialized_view' | 'procedure' | 'function' | 'trigger';
  export interface ObjectLocation { connectionId: number; database: string; schema: string | null; kind: ObjectKind; name: string | null; table: string | null; lookupName: string | null }
  export const objectApi: {
      definition(loc: ObjectLocation, refresh?: boolean): Promise<{ definition: string | null; version: string | null; info: ObjectEditorInfo; parameters: RoutineParameter[] }>;
      preview(loc: ObjectLocation, statement: string, baseVersion: string | null): Promise<ObjectPlan>;
      apply(loc: ObjectLocation, statement: string, baseVersion: string | null, planHash: string): Promise<ObjectApplyResponse>;
      action(loc: ObjectLocation, action: ObjectAction, opts: { newName?: string; confirmName?: string; dryRun: boolean }): Promise<ObjectPlan | ObjectActionResult>;
      maintenance(table: TableLocation, action: MaintenanceAction, dryRun: boolean): Promise<ObjectPlan | { messages: string[] }>;
      run(loc: ObjectLocation, args: (string | null)[]): Promise<QueryRun>;
  };
  export function useObjectEditor(initial: string, version: string | null): {
      text: Ref<string>; dirty: ComputedRef<boolean>; version: Ref<string | null>;
      reset(definition: string, version: string | null): void;
  };
  export function objectTemplate(engine: EngineType, kind: ObjectKind, loc: { database: string; schema: string | null; table: string | null }): string;
  // useObjectTabs additions:
  openObject(params: DefinitionTabParams): void;            // existing openDefinition, now also views/matviews
  openNewObject(loc: { connectionId: number; database: string; schema: string | null; kind: ObjectKind; table: string | null }): void;
  ```
  `DefinitionTabParams.objectType` widens to `ObjectKind`; for views
  `lookupName = name`, `table = null`, `arguments = null`.

`ObjectEditor.vue` props: `location: ObjectLocation`, `engine`, `canModify`,
`canExecute`, `definition`, `version`, `info`, `parameters`. Emits `saved(ObjectLocation)`,
`reload`. Toolbar test ids: `object-preview`, `object-save`
("Create" when new), `object-revert`, `object-run-toggle` (routines and
`canExecute` only). Banners: `object-stale` (+ `object-stale-reload`),
`object-failure` ("Statement i of n failed: …" + "The original was restored." /
"Restoring the original failed: …"), `object-error`. Read-only (no
`canModify`): editor `readOnly`, no save/preview, hint with the permission.
Ctrl+S saves; close guard and beforeunload as 6A.

- [ ] **Step 1: Failing tests:**
  - templates: each engine/kind returns a statement the parser grammar
    accepts (assert it starts with the expected head and contains the
    location's qualified name); SQLite has no procedure/function templates.
  - `useObjectEditor`: dirty after edit, clean after reset.
  - `ObjectEditor.spec`: save previews then applies with the plan hash;
    stale 409 keeps the text and shows the banner; failure with `restored:
    true` shows "The original was restored."; read-only users see no Save;
    closing a dirty tab asks (close guard).
- [ ] **Step 2: Run** `npx vitest run resources/js/composables/useObjectEditor.spec.ts resources/js/components/objects resources/js/utils/objectTemplates.spec.ts`. Expected: FAIL.
- [ ] **Step 3: Implement.** Monaco in a plain (non-script) mode: SQL language,
  the app themes, no run-statement keybindings. ObjectTab loads
  `objectApi.definition` when shown (`useLoadWhenActive`); on `saved` with a
  changed name it closes itself and opens the new object (as 6A rename);
  NewObjectTab prefills the template and, on save, closes and opens the
  created object, then `requestExplorerReload`.
- [ ] **Step 4: Run.** Expected: PASS; `npx vue-tsc --noEmit` clean.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 9: Run panel, action dialogs, maintenance, explorer menus

**Files:**
- Create: `components/objects/RoutineRunPanel.vue`, `ObjectActionDialog.vue`, `MaintenanceDialog.vue`
- Modify: `ObjectEditor.vue` (mount the run panel), `ExplorerPanel.vue`,
  `utils/explorerNodes.ts` (group node helpers for Views/Procedures/Functions/Triggers
  like 6A `tableGroupNode`), `WelcomeTab.vue` (phase 6 done: true, detail
  "Tables, views, routines and triggers")
- Test: `RoutineRunPanel.spec.ts`, `ObjectActionDialog.spec.ts`,
  `MaintenanceDialog.spec.ts`, `explorerNodes.spec.ts`

**Interfaces:**
- Consumes: Tasks 7–8; `QueryResults.vue` (props `run, requestError, running,
  elapsedMs, exportName`).
- Produces: explorer items (shown only when the engine's `info` offers them;
  disabled with the permission hint when missing, as 6A `schemaHint`):
  - on a database/schema or the matching group: "New View…", "New
    Materialized View…" (PG), "New Procedure…", "New Function…" (not
    SQLite); on a table and on a Triggers group: "New Trigger…";
  - on a view/matview: "Edit Definition", "Rename…", "Drop…", matview
    "Refresh";
  - on routines/triggers: "Rename…" (where offered), "Drop…", PG triggers
    "Enable"/"Disable" (whichever applies, from `TriggerInfo.enabled`);
  - on a table: "Analyze…", "Optimize…" (MySQL), "Vacuum…" (PG, SQLite);
  - PG triggers with `enabled === false` are shown dimmed with "(disabled)".

Run panel: one input per IN/INOUT parameter (`data-testid="run-arg"`, label
`name (type)`), a NULL checkbox each (`run-arg-null`), `run-submit`; results
in `QueryResults`. OUT-only parameters are listed, not editable.

ObjectActionDialog: same pattern as 6A `TableActionDialog` (dry-run SQL on
open and on input, `action-new-name`, `action-confirm-name` for drop,
`action-sql`, `action-confirm`, error in `role=alert`; on success
`requestExplorerReload` and close the object's tabs for rename/drop with
force). MaintenanceDialog: dry-run SQL, the "may take long / locks the
table" warning, SQLite vacuum "whole database" warning, engine messages after
running (`maintenance-messages`).

- [ ] **Step 1: Failing tests:**
  - run panel: arguments sent in order with NULLs; OUT-only parameters not
    sent; results rendered.
  - action dialog: rename dry-run then apply closes old tabs and reloads the
    explorer; drop disabled until the exact name; enable/disable sends the
    action; a refusal leaves tabs open.
  - maintenance: dry-run SQL shown; messages shown after run.
  - explorerNodes: group node ids for views/routines/triggers.
- [ ] **Step 2: Run** the specs. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** all Vitest + vue-tsc. Expected: PASS.
- [ ] **Step 5: Commit** (leave uncommitted).

---

### Task 10: Docs, full verification and browser check

**Files:**
- Create: `docs/phase-6b-object-management.md` (UI, endpoints, permissions,
  per-engine table: save path, rename, enable/disable, maintenance;
  limitations: MySQL non-atomic with restore, DEFINER rule, PG qualified
  names, no CASCADE, MySQL 8 unverified)
- Modify: `README.md` (Phase 6 complete), `.env.example`
  (`DB_CONNECTIONS_SCHEMA_MAX_STATEMENT_BYTES`)

- [ ] **Step 1:** Write the docs; check every claim against the code.
- [ ] **Step 2:** Run every check in Global Constraints. Expected: all green.
- [ ] **Step 3: Browser check** on MariaDB, PostgreSQL and SQLite with a
  scratch `dbstudio_it_ui_objects` database/file: create/edit/rename/drop a
  view; create/edit/run a procedure and a function (IN/OUT); edit a trigger;
  MySQL save that fails (restored banner); PG trigger function in use edited;
  PG enable/disable and matview refresh; analyze/optimize/vacuum; read-only
  user view. Drop the scratch databases/file afterwards.
- [ ] **Step 4: Commit** (leave uncommitted).
