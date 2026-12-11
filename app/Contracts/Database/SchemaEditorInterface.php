<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\TableAction;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * The table designer's capability (Phase 6A, DriverFeature::SchemaEditing): read a
 * table's full definition, turn a desired definition into engine-specific DDL, and run
 * it as atomically as the engine allows.
 *
 * DDL is generated here, never in the browser: identifiers are quoted by the driver,
 * literals are escaped by it, and types must match the engine's type grammar.
 */
interface SchemaEditorInterface
{
    /**
     * The live definition, or null when the table does not exist.
     *
     * @throws DatabaseDriverException
     */
    public function readTableDefinition(TableReference $table): ?TableDefinition;

    /**
     * The statements that turn `$current` into `$desired` (`$current` null: create).
     *
     * @throws SchemaChangeRejectedException when the change is invalid or unsupported (nothing runs)
     * @throws DatabaseDriverException when metadata needed for the plan cannot be read
     */
    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan;

    /**
     * Run a plan: in one transaction where DDL is transactional, else statement by
     * statement, stopping at the first failure.
     *
     * @throws DatabaseDriverException when the connection fails (anything open is rolled back)
     */
    public function applySchemaPlan(SchemaChangePlan $plan, QueryOptions $options): SchemaApplyResult;

    /**
     * @throws SchemaChangeRejectedException
     */
    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan;

    /**
     * Foreign keys of other tables that reference `$table`.
     *
     * @return list<ReferencingForeignKey>
     *
     * @throws DatabaseDriverException
     */
    public function referencingForeignKeys(TableReference $table): array;

    /**
     * What the designer may offer for this engine.
     *
     * @return array{types: list<string>, defaultExpressions: list<string>, referentialActions: list<string>, indexMethods: list<string>, supportsColumnOrder: bool, supportsAutoIncrement: bool, tableOptions: list<string>}
     */
    public function schemaEditorInfo(): array;
}
