<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;

/**
 * The object editor's capability (Phase 6B, DriverFeature::ObjectEditing): views,
 * materialized views, procedures, functions and triggers edited as their CREATE
 * statement, routines run with bound arguments, and table maintenance.
 *
 * The user's statement runs verbatim; every other statement (drop, rename, temporary
 * copy, restore, call) is written here with quoted identifiers.
 */
interface ObjectEditorInterface
{
    /**
     * A runnable CREATE statement, or null when the object does not exist.
     *
     * @throws DatabaseDriverException
     */
    public function readObjectDefinition(ObjectReference $object): ?string;

    /**
     * Whether an object of this kind and name exists (a routine: any overload; a
     * trigger: on its table when one is given).
     *
     * @throws DatabaseDriverException
     */
    public function objectExists(ObjectReference $object): bool;

    /**
     * The statements that replace `$existing` (null: create) by what `$head` creates.
     *
     * @throws SchemaChangeRejectedException when the statement creates something else or the change is unsupported
     * @throws DatabaseDriverException
     */
    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan;

    /**
     * Runs the plan and checks that `$target` exists with its kind: before the commit
     * where DDL is transactional (else the change is rolled back), after it on MySQL.
     *
     * @throws DatabaseDriverException when the connection fails
     */
    public function applyObjectPlan(ObjectSavePlan $plan, ObjectReference $target, QueryOptions $options): ObjectApplyResult;

    /**
     * @throws SchemaChangeRejectedException
     * @throws DatabaseDriverException
     */
    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan;

    /**
     * @throws SchemaChangeRejectedException
     */
    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan;

    /**
     * Runs maintenance statements (outside a transaction where the engine requires it).
     *
     * @return list<string> The engine's messages.
     *
     * @throws DatabaseDriverException
     */
    public function runMaintenance(SchemaChangePlan $plan, QueryOptions $options): array;

    /**
     * @return list<RoutineParameter>
     *
     * @throws SchemaChangeRejectedException when the routine has parameters the runner cannot pass
     * @throws DatabaseDriverException
     */
    public function routineParameters(ObjectReference $routine): array;

    /**
     * @param  list<?string>  $arguments  One per IN / INOUT parameter, in order; bound, never interpolated.
     *
     * @throws SchemaChangeRejectedException
     * @throws DatabaseDriverException
     */
    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult;

    /**
     * What the object editor may offer for this engine.
     *
     * @return array{kinds: list<string>, rename: list<string>, triggerToggle: bool, maintenance: list<string>, definerClause: bool}
     */
    public function objectEditorInfo(): array;
}
