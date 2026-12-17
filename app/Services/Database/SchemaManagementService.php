<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\SchemaEditorInterface;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaLimits;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DriverFeature;
use App\Enums\TableAction;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\DataRequestRejectedException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;

/**
 * The table designer (Phase 6A): reads a table's full definition, previews the DDL that
 * turns it into the definition the user edited, and applies exactly the previewed plan.
 *
 * - The designer sends back the version it loaded; a table changed since is refused
 *   (schema_stale) instead of being overwritten.
 * - Apply re-plans from the live table and refuses a plan that differs from the preview
 *   (preview_mismatch), so what runs is what the user reviewed.
 * - Drop is refused while other tables' foreign keys reference the table (no CASCADE);
 *   truncate needs the explicit cascade option then.
 * - Every applied change and table action is audited (statements, never credentials) and
 *   flushes the user's metadata cache for the profile.
 *
 * Callers authorize the profile ("use"); changes also need the schema.modify permission.
 */
final class SchemaManagementService
{
    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseMetadataService $metadata,
        private readonly ConnectionConfigFactory $configs,
        private readonly MetadataCache $cache,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{definition: TableDefinition, version: string, info: array<string, mixed>, referencedBy: list<ReferencingForeignKey>}
     *
     * @throws DatabaseDriverException
     */
    public function definition(User $user, ConnectionProfile $profile, TableReference $table): array
    {
        [$driver, $table] = $this->open($user, $profile, $table);
        $definition = $this->current($driver, $table);

        return [
            'definition' => $definition,
            'version' => $definition->version(),
            'info' => $driver->schemaEditorInfo(),
            'referencedBy' => $driver->referencingForeignKeys($definition->table),
        ];
    }

    /**
     * What the engine's designer offers (types, defaults, options), for a new table.
     *
     * @return array<string, mixed>
     *
     * @throws DatabaseDriverException
     */
    public function editorInfo(User $user, ConnectionProfile $profile, string $database): array
    {
        $this->metadata->ensureConnected($user, $profile);

        return $this->editor($profile, $database)->schemaEditorInfo();
    }

    /**
     * @param  TableReference|null  $existing  The table being edited; null creates $target.
     *
     * @throws DatabaseDriverException
     */
    public function preview(User $user, ConnectionProfile $profile, ?TableReference $existing, TableReference $target, TableDefinition $desired, ?string $baseVersion): SchemaChangePlan
    {
        [$driver] = $this->open($user, $profile, $existing ?? $target);

        return $this->plan($driver, $profile, $existing, $target, $desired, $baseVersion)['plan'];
    }

    /**
     * @throws DatabaseDriverException
     */
    public function apply(User $user, ConnectionProfile $profile, ?TableReference $existing, TableReference $target, TableDefinition $desired, ?string $baseVersion, string $planHash): SchemaApplyResult
    {
        [$driver] = $this->open($user, $profile, $existing ?? $target);
        ['plan' => $plan, 'current' => $current, 'desired' => $desired] = $this->plan($driver, $profile, $existing, $target, $desired, $baseVersion);

        if (! hash_equals($plan->hash(), $planHash)) {
            throw new SchemaChangeRejectedException('The changes differ from the preview you saw. Review them again before applying.', 'preview_mismatch');
        }

        if ($plan->isEmpty()) {
            return new SchemaApplyResult(true, []);
        }

        return $this->run($driver, $user, $profile, $desired->table, $current === null ? 'create' : 'alter', $plan);
    }

    /**
     * Create a table for an import, on the import's own connection (a worker has no
     * explorer connection): as apply() does for a new table.
     *
     * @throws DatabaseDriverException
     */
    public function createForImport(User $user, ConnectionProfile $profile, DatabaseDriverInterface $driver, TableReference $target, TableDefinition $desired, string $planHash): SchemaApplyResult
    {
        $driver = $this->asEditor($driver);
        ['plan' => $plan, 'desired' => $desired] = $this->plan($driver, $profile, null, $target, $desired, null);

        if (! hash_equals($plan->hash(), $planHash)) {
            throw new SchemaChangeRejectedException('The new table differs from the preview you saw. Start the import again.', 'preview_mismatch');
        }

        return $this->run($driver, $user, $profile, $desired->table, 'create', $plan);
    }

    /**
     * Drop the table an import created, when it is still empty.
     *
     * @return bool Whether it was dropped.
     *
     * @throws DatabaseDriverException
     */
    public function dropEmptyForImport(User $user, ConnectionProfile $profile, DatabaseDriverInterface $driver, TableReference $table): bool
    {
        $driver = $this->asEditor($driver);

        if ($driver->readTableDefinition($table) === null || $driver->getTableData($table, new TableDataRequest(perPage: 1))->rows !== []) {
            return false;
        }

        return $this->run($driver, $user, $profile, $table, TableAction::Drop->value, $driver->planTableAction($table, TableAction::Drop, null, false))->succeeded;
    }

    /**
     * The table as it is now, after a successful apply (null when it is gone).
     *
     * @throws DatabaseDriverException
     */
    public function find(User $user, ConnectionProfile $profile, TableReference $table): ?TableDefinition
    {
        [$driver, $table] = $this->open($user, $profile, $table);

        return $driver->readTableDefinition($table);
    }

    /**
     * Rename, truncate or drop a table. A dry run returns the plan and runs nothing.
     *
     * @throws DatabaseDriverException
     */
    public function action(User $user, ConnectionProfile $profile, TableReference $table, TableAction $action, ?string $newName, bool $cascade, ?string $confirmName, bool $dryRun): SchemaChangePlan|SchemaApplyResult
    {
        [$driver, $table] = $this->open($user, $profile, $table);
        $current = $this->current($driver, $table);
        $table = $current->table;

        if ($action === TableAction::Rename) {
            if ($newName === null || $newName === '') {
                throw new SchemaChangeRejectedException('Enter the new table name.');
            }

            $this->assertAbsent($driver, new TableReference($newName, $table->schema, $table->database));
        }

        if ($action === TableAction::Drop && ! $dryRun && $confirmName !== $table->name) {
            throw new SchemaChangeRejectedException('Type the table name exactly as shown to confirm the drop.');
        }

        if ($action === TableAction::Drop || ($action === TableAction::Truncate && ! $cascade)) {
            $referencing = $driver->referencingForeignKeys($table);

            if ($referencing !== []) {
                throw new SchemaChangeRejectedException(sprintf(
                    '“%s” is referenced by %s. %s',
                    $table->name,
                    implode(', ', array_map(static fn (ReferencingForeignKey $key): string => $key->displayName(), $referencing)),
                    $action === TableAction::Drop ? 'Drop those foreign keys first.' : 'Drop those foreign keys first, or truncate with cascade.',
                ), 'referenced_table');
            }
        }

        $plan = $driver->planTableAction($table, $action, $newName, $cascade);

        if ($dryRun) {
            return $plan;
        }

        return $this->run($driver, $user, $profile, $table, $action->value, $plan);
    }

    /**
     * @return array{plan: SchemaChangePlan, current: TableDefinition|null, desired: TableDefinition}
     *
     * @throws DatabaseDriverException
     */
    private function plan(DatabaseDriverInterface&SchemaEditorInterface $driver, ConnectionProfile $profile, ?TableReference $existing, TableReference $target, TableDefinition $desired, ?string $baseVersion): array
    {
        $this->assertWithinLimits($desired);
        $schema = $profile->type->supportsSchemas() ? $target->schema : null;
        $desired = new TableDefinition(
            new TableReference($desired->table->name, $schema, $target->database),
            $desired->columns,
            $desired->primaryKey,
            $desired->indexes,
            $desired->foreignKeys,
            $desired->options,
            $desired->primaryKeyName,
            $desired->checkConstraints,
            $desired->originalSql,
        );
        $current = null;

        if ($existing !== null) {
            $current = $this->current($driver, new TableReference($existing->name, $schema, $existing->database));

            if ($baseVersion === null || ! hash_equals($current->version(), $baseVersion)) {
                throw new SchemaChangeRejectedException('The table was changed since you opened it. Reload the structure and make your changes again.', 'schema_stale');
            }

            if (strcasecmp($current->table->name, $desired->table->name) !== 0) {
                $this->assertAbsent($driver, $desired->table);
            }
        } else {
            $this->assertAbsent($driver, $desired->table);
        }

        return ['plan' => $driver->planTableChange($current, $desired), 'current' => $current, 'desired' => $desired];
    }

    /**
     * @throws DatabaseDriverException
     */
    private function run(DatabaseDriverInterface&SchemaEditorInterface $driver, User $user, ConnectionProfile $profile, TableReference $table, string $action, SchemaChangePlan $plan): SchemaApplyResult
    {
        $result = $driver->applySchemaPlan($plan, $this->connections->queryOptions(null, null, false, $this->configs->fromProfile($profile)));

        if ($result->applied !== []) {
            $this->cache->flush($user->id, $profile->id);
        }

        $this->audit->record('schema.change', $user, [
            'connection_id' => $profile->id,
            'database' => $table->database,
            'schema' => $table->schema,
            'table' => $table->name,
            'action' => $action,
            'status' => $result->status(),
            'statements' => count($plan->statements),
            'sql' => implode(";\n", $plan->statements),
            'failed_index' => $result->failedIndex,
            'duration_ms' => $result->timeMs,
        ]);

        return $result;
    }

    /**
     * @throws DataRequestRejectedException
     */
    private function current(SchemaEditorInterface $driver, TableReference $table): TableDefinition
    {
        return $driver->readTableDefinition($table)
            ?? throw new DataRequestRejectedException(sprintf('Table “%s” was not found.', $table->name), 'object_not_found');
    }

    private function assertAbsent(SchemaEditorInterface $driver, TableReference $table): void
    {
        if ($driver->readTableDefinition($table) !== null) {
            throw new SchemaChangeRejectedException(sprintf('A table named “%s” already exists.', $table->name));
        }
    }

    private function assertWithinLimits(TableDefinition $desired): void
    {
        $limits = SchemaLimits::fromConfig((array) config('database-connections.schema', []));

        foreach ([
            'columns' => [count($desired->columns), $limits->maxColumns],
            'indexes' => [count($desired->indexes), $limits->maxIndexes],
            'foreign keys' => [count($desired->foreignKeys), $limits->maxForeignKeys],
        ] as $what => [$count, $max]) {
            if ($count > $max) {
                throw new SchemaChangeRejectedException(sprintf('At most %d %s are allowed in one table.', $max, $what));
            }
        }
    }

    /**
     * @return array{DatabaseDriverInterface&SchemaEditorInterface, TableReference}
     *
     * @throws DatabaseDriverException
     */
    private function open(User $user, ConnectionProfile $profile, TableReference $table): array
    {
        // Before anything is read or opened: the profile must be connected for this user.
        $this->metadata->ensureConnected($user, $profile);

        $table = new TableReference($table->name, $profile->type->supportsSchemas() ? $table->schema : null, $table->database);

        return [$this->editor($profile, $table->database), $table];
    }

    /**
     * @throws DatabaseDriverException
     */
    private function editor(ConnectionProfile $profile, ?string $database): DatabaseDriverInterface&SchemaEditorInterface
    {
        // As for metadata: engines that bind a connection to one database (PostgreSQL)
        // get a connection per database; the others qualify table names with it.
        $driver = $this->connections->connection(
            $this->configs->fromProfile($profile),
            $database !== null && $profile->type->databaseBoundConnections() ? $database : null,
        );

        return $this->asEditor($driver);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function asEditor(DatabaseDriverInterface $driver): DatabaseDriverInterface&SchemaEditorInterface
    {
        if (! $driver instanceof SchemaEditorInterface || ! $driver->capabilities()->supports(DriverFeature::SchemaEditing)) {
            throw new SchemaChangeRejectedException('The table designer is not available for this database engine yet.', 'unsupported_change');
        }

        return $driver;
    }
}
