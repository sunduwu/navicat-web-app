<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\ChangeSetResult;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\DataLimits;
use App\Data\Database\Records\RowChange;
use App\Data\Database\Records\TableEditing;
use App\Data\Database\Records\TablePage;
use App\Data\Database\Records\TableShape;
use App\Drivers\Pdo\PdoValueConverter;
use App\Enums\DriverFeature;
use App\Enums\Permission;
use App\Enums\RowChangeType;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\DataRequestRejectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Throwable;

/**
 * The table data viewer (Phase 5): pages of rows with server-side sorting, filtering and
 * search, and the user's pending edits applied in one transaction.
 *
 * - Columns, keys and the object's kind come from the explorer's metadata (cached per
 *   user); the driver checks every column name again against the live table.
 * - Pages are read in the engine's read-only mode, whatever the user may do.
 * - A row is identified by the primary key, else by a unique key on NOT NULL columns.
 *   Without one, rows can be added but not edited or deleted: an UPDATE by all of a
 *   row's values could change several identical rows.
 * - Every UPDATE and DELETE must touch exactly one row, else everything is rolled back.
 *
 * Callers authorize the profile ("use"); edits also need the records.modify permission.
 */
final class TableDataService
{
    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseMetadataService $metadata,
        private readonly ExplorerCatalog $catalog,
        private readonly ConnectionConfigFactory $configs,
        private readonly DataLimits $limits,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws DataRequestRejectedException when the table does not exist
     * @throws DatabaseDriverException
     */
    public function page(User $user, ConnectionProfile $profile, TableReference $table, TableDataRequest $request, bool $refresh = false): TablePage
    {
        [$driver, $shape] = $this->open($user, $profile, $table, $refresh);
        $orderBy = $request->orderBy !== [] ? $request->orderBy : array_map(
            static fn (string $column): SortClause => new SortClause($column),
            $shape->key ?? [],
        );
        $perPage = min($request->perPage, $this->limits->maxPageSize);
        $config = $this->configs->fromProfile($profile);

        $result = $driver->getTableData($shape->table, new TableDataRequest(
            page: $request->page,
            perPage: $perPage,
            orderBy: $orderBy,
            // In the shape's column order, which the response describes.
            columns: $shape->columnNames(),
            filter: $request->filter,
            search: $request->search,
        ), $this->connections->queryOptions($perPage, null, true, $config));

        return new TablePage($shape, $result, $request->page, $perPage, $orderBy, ! $user->can(Permission::ModifyRecords->value, $profile));
    }

    /**
     * The table's columns, row key and estimated size, for other features that read it.
     *
     * @throws DataRequestRejectedException when the table does not exist
     * @throws DatabaseDriverException
     */
    public function describe(User $user, ConnectionProfile $profile, TableReference $table): TableShape
    {
        return $this->open($user, $profile, $table, false)[1];
    }

    /**
     * Exact number of rows matching the filter and search (may be slow on large tables,
     * so it is only read when the user asks).
     *
     * @throws DataRequestRejectedException
     * @throws DatabaseDriverException
     */
    public function count(User $user, ConnectionProfile $profile, TableReference $table, ?RowFilter $filter, ?string $search): int
    {
        [$driver, $shape] = $this->open($user, $profile, $table, false);
        $config = $this->configs->fromProfile($profile);

        $result = $driver->getTableData($shape->table, new TableDataRequest(
            perPage: 1,
            columns: [$shape->columns[0]->name],
            withTotal: true,
            filter: $filter,
            search: $search,
        ), $this->connections->queryOptions(1, null, true, $config));

        return $result->totalRows ?? 0;
    }

    /**
     * Apply the changes in order, in one transaction (or, for a dry run, only return the
     * SQL that would run).
     *
     * @param  list<RowChange>  $changes
     *
     * @throws DataRequestRejectedException when the changes are not allowed or invalid (nothing ran)
     * @throws DatabaseDriverException when the connection cannot be used
     */
    public function apply(User $user, ConnectionProfile $profile, TableReference $table, array $changes, bool $dryRun): ChangeSetResult
    {
        [$driver, $shape] = $this->open($user, $profile, $table, false);
        $this->assertChangesAllowed($shape, $changes);

        if (! $this->canEditRows($driver)) {
            throw new DataRequestRejectedException('Editing rows is not supported for this database engine.', 'editing_unsupported');
        }

        $this->assertValuesKept($driver, $shape, $changes);

        if ($dryRun) {
            return ChangeSetResult::preview(array_map(
                static fn (RowChange $change): string => $driver->rowChangePreview($shape->table, $change),
                $changes,
            ));
        }

        $result = $this->run($driver, $shape, $changes, $this->connections->queryOptions(1, null, false, $this->configs->fromProfile($profile)));

        $this->audit->record('records.change', $user, [
            'connection_id' => $profile->id,
            'database' => $shape->table->database,
            'schema' => $shape->table->schema,
            'table' => $shape->table->name,
            'status' => $result->status(),
            'changes' => count($changes),
            'inserted' => $result->inserted,
            'updated' => $result->updated,
            'deleted' => $result->deleted,
            'duration_ms' => (int) round($result->timeMs),
        ]);

        return $result;
    }

    /**
     * @param  list<RowChange>  $changes
     *
     * @throws DatabaseDriverException
     */
    private function run(DatabaseDriverInterface&RecordEditorInterface $driver, TableShape $shape, array $changes, QueryOptions $options): ChangeSetResult
    {
        $started = hrtime(true);
        $counts = ['insert' => 0, 'update' => 0, 'delete' => 0];
        $elapsed = static fn (): float => (hrtime(true) - $started) / 1e6;

        $driver->beginTransaction();

        try {
            foreach ($changes as $index => $change) {
                $statement = $driver->rowChangeStatement($shape->table, $change);

                try {
                    $affected = $statement->affectedRows($driver->executeQuery($statement->sql, $statement->bindings, $options)) ?? 0;
                } catch (QueryExecutionException $exception) {
                    $driver->rollBackTransaction();

                    return ChangeSetResult::failed($index, $exception->errorCode(), $exception->getMessage(), $exception->sqlState, $elapsed());
                }

                $failure = $this->unexpectedRowCount($driver, $shape, $change, $affected, $options);

                if ($failure !== null) {
                    $driver->rollBackTransaction();

                    return ChangeSetResult::failed($index, $failure[0], $failure[1], null, $elapsed());
                }

                $counts[$change->type->value]++;
            }

            $driver->commitTransaction();
        } catch (Throwable $exception) {
            // Timeout, lost connection, failed COMMIT, a bug…: nothing may stay half-applied.
            try {
                $driver->rollBackTransaction();
            } catch (Throwable) {
                // The original error is the one to report.
            }

            throw $exception;
        }

        return new ChangeSetResult(
            true,
            inserted: $counts['insert'],
            updated: $counts['update'],
            deleted: $counts['delete'],
            timeMs: $elapsed(),
        );
    }

    /**
     * Why an UPDATE or DELETE did not touch exactly one row, or null when it did.
     *
     * @return array{string, string}|null [error code, message]
     *
     * @throws DatabaseDriverException
     */
    private function unexpectedRowCount(RecordEditorInterface $driver, TableShape $shape, RowChange $change, int $affected, QueryOptions $options): ?array
    {
        if ($change->type === RowChangeType::Insert || $affected === 1) {
            return null;
        }

        // MySQL reports 0 for an UPDATE whose values were already the same.
        $matching = $change->type === RowChangeType::Update && $affected === 0
            ? $driver->countRowsWithKey($shape->table, $change->key, $options)
            : $affected;

        return match (true) {
            $matching === 1 => null,
            $matching === 0 => ['row_not_found', 'The row was not found: it may have been changed or deleted by someone else. Refresh the data and try again.'],
            default => ['key_not_unique', sprintf('The key matched %d rows, so nothing was changed.', $matching)],
        };
    }

    /**
     * @param  list<RowChange>  $changes
     *
     * @throws DataRequestRejectedException
     */
    private function assertChangesAllowed(TableShape $shape, array $changes): void
    {
        if ($changes === []) {
            throw new DataRequestRejectedException('There are no changes to apply.', 'invalid_changes');
        }

        if (count($changes) > $this->limits->maxChanges) {
            throw new DataRequestRejectedException(sprintf('At most %d changes can be applied at once.', $this->limits->maxChanges), 'invalid_changes');
        }

        foreach ($changes as $index => $change) {
            $allowed = match ($change->type) {
                RowChangeType::Insert => $shape->editing->insert,
                RowChangeType::Update => $shape->editing->update,
                RowChangeType::Delete => $shape->editing->delete,
            };

            if (! $allowed) {
                throw new DataRequestRejectedException($shape->editing->reason ?? 'These rows cannot be changed.', 'editing_not_allowed');
            }

            $problem = $this->changeProblem($shape, $change);

            if ($problem !== null) {
                throw new DataRequestRejectedException(sprintf('Change %d: %s', $index + 1, $problem), 'invalid_changes');
            }
        }
    }

    /**
     * Refuse, before anything runs, text the server would store differently (preview
     * included: it shows what would be applied).
     *
     * @param  list<RowChange>  $changes
     *
     * @throws DataRequestRejectedException
     * @throws DatabaseDriverException
     */
    private function assertValuesKept(RecordEditorInterface $driver, TableShape $shape, array $changes): void
    {
        foreach ($changes as $index => $change) {
            foreach ($change->values as $name => $value) {
                $column = $shape->column((string) $name);
                $problem = $column !== null && is_string($value) ? $driver->valueProblem($column, $value) : null;

                if ($problem !== null) {
                    throw new DataRequestRejectedException(sprintf('Change %d: column "%s": %s', $index + 1, $name, $problem), 'invalid_changes');
                }
            }
        }
    }

    private function changeProblem(TableShape $shape, RowChange $change): ?string
    {
        if ($change->type !== RowChangeType::Insert) {
            $keyColumns = array_keys($change->key);
            $expected = $shape->key ?? [];

            if (count($keyColumns) !== count($expected) || array_diff($expected, $keyColumns) !== []) {
                return sprintf('the row must be identified by %s.', implode(', ', $expected));
            }
        }

        foreach (array_keys($change->values) as $name) {
            $column = $shape->column((string) $name);

            if ($column === null) {
                return sprintf('unknown column "%s".', $name);
            }

            if (! $column->writable()) {
                return sprintf('column "%s" cannot be edited here (%s).', $name, $column->readOnlyReason());
            }
        }

        return null;
    }

    /**
     * The connection to read the table with, and what the viewer knows about the table.
     *
     * @return array{DatabaseDriverInterface, TableShape}
     *
     * @throws DataRequestRejectedException
     * @throws DatabaseDriverException
     */
    private function open(User $user, ConnectionProfile $profile, TableReference $table, bool $refresh): array
    {
        // Before anything is read or opened: the profile must be connected for this user.
        $this->metadata->ensureConnected($user, $profile);

        $table = new TableReference($table->name, $profile->type->supportsSchemas() ? $table->schema : null, $table->database);
        $driver = $this->driver($profile, $table);

        return [$driver, $this->shape($user, $profile, $table, $refresh, $this->canEditRows($driver) ? $driver : null)];
    }

    /**
     * @phpstan-assert-if-true RecordEditorInterface $driver
     */
    private function canEditRows(DatabaseDriverInterface $driver): bool
    {
        return $driver instanceof RecordEditorInterface && $driver->capabilities()->supports(DriverFeature::RecordEditing);
    }

    /**
     * @throws DataRequestRejectedException
     * @throws DatabaseDriverException
     */
    private function shape(User $user, ConnectionProfile $profile, TableReference $table, bool $refresh, ?RecordEditorInterface $editor): TableShape
    {
        $object = $this->object($user, $profile, $table, $refresh);
        $structure = $object === null ? null : $this->catalog->structure($user, $profile, $table, $refresh);

        if ($object === null || $structure === null || $structure['columns'] === []) {
            throw new DataRequestRejectedException(sprintf('"%s" does not exist or you cannot read it.', $table->displayName()), 'object_not_found');
        }

        $columns = array_values(array_map(static fn (array $column): DataColumn => new DataColumn(
            name: (string) $column['name'],
            dataType: (string) $column['dataType'],
            nullable: (bool) $column['nullable'],
            default: is_string($column['default'] ?? null) ? $column['default'] : null,
            autoIncrement: (bool) ($column['autoIncrement'] ?? false),
            primaryKey: (bool) ($column['primaryKey'] ?? false),
            generated: is_string($column['generationExpression'] ?? null) && $column['generationExpression'] !== '',
            binary: PdoValueConverter::isBinaryType((string) $column['dataType']),
            collation: is_string($column['collation'] ?? null) ? $column['collation'] : null,
            readOnly: $editor?->columnReadOnlyReason((string) $column['dataType'], (bool) ($column['autoIncrement'] ?? false)),
            hidden: (bool) ($column['hidden'] ?? false),
        ), $structure['columns']));

        $kind = (string) $object['kind'];
        $key = $kind === 'table' ? $this->rowKey($columns, $structure['indexes']) : null;

        return new TableShape(
            $table,
            $kind,
            $columns,
            $key,
            $this->editing($user, $profile, $kind, $key, $editor !== null),
            is_int($object['rowEstimate'] ?? null) ? $object['rowEstimate'] : null,
        );
    }

    /**
     * The table or view in the explorer's object list (read again once when missing,
     * in case it was created since the list was cached).
     *
     * @return array<string, mixed>|null
     *
     * @throws DatabaseDriverException
     */
    private function object(User $user, ConnectionProfile $profile, TableReference $table, bool $refresh): ?array
    {
        foreach ($refresh ? [true] : [false, true] as $reload) {
            foreach ($this->catalog->objects($user, $profile, (string) $table->database, $table->schema, $reload) as $object) {
                if (($object['name'] ?? null) === $table->name) {
                    return $object;
                }
            }
        }

        return null;
    }

    /**
     * Primary key columns, else those of a unique index on NOT NULL, non-binary columns
     * (without a predicate or expressions), else null.
     *
     * @param  list<DataColumn>  $columns
     * @param  list<array<string, mixed>>  $indexes
     * @return list<string>|null
     */
    private function rowKey(array $columns, array $indexes): ?array
    {
        $byName = [];

        foreach ($columns as $column) {
            $byName[$column->name] = $column;
        }

        $usable = static function (mixed $names, bool $primary) use ($byName): bool {
            if (! is_array($names) || $names === []) {
                return false;
            }

            foreach ($names as $name) {
                $column = is_string($name) ? ($byName[$name] ?? null) : null;

                if ($column === null || $column->binary || (! $primary && $column->nullable)) {
                    return false;
                }
            }

            return true;
        };

        foreach ($indexes as $index) {
            if (($index['primary'] ?? false) === true && $usable($index['columns'] ?? null, true)) {
                return array_values(array_map('strval', $index['columns']));
            }
        }

        $primary = array_values(array_map(
            static fn (DataColumn $column): string => $column->name,
            array_filter($columns, static fn (DataColumn $column): bool => $column->primaryKey),
        ));

        if ($primary !== [] && $usable($primary, true)) {
            return $primary;
        }

        foreach ($indexes as $index) {
            if (($index['unique'] ?? false) === true && ($index['predicate'] ?? null) === null && $usable($index['columns'] ?? null, false)) {
                return array_values(array_map('strval', $index['columns']));
            }
        }

        return null;
    }

    /**
     * @param  list<string>|null  $key
     */
    private function editing(User $user, ConnectionProfile $profile, string $kind, ?array $key, bool $engineEdits): TableEditing
    {
        if (! $user->can(Permission::ModifyRecords->value, $profile)) {
            return TableEditing::none('You need the “Modify records” permission to change data.');
        }

        if ($kind !== 'table') {
            return TableEditing::none('Views are read-only here: change the rows of their tables.');
        }

        if (! $engineEdits) {
            return TableEditing::none('Editing rows is not supported for this database engine yet.');
        }

        if ($key === null) {
            return new TableEditing(true, false, false, 'The table has no primary key or unique key on NOT NULL columns: rows can be added, but not edited or deleted.');
        }

        return new TableEditing(true, true, true);
    }

    /**
     * @throws DatabaseDriverException
     */
    private function driver(ConnectionProfile $profile, TableReference $table): DatabaseDriverInterface
    {
        // As for metadata: engines that bind a connection to one database (PostgreSQL)
        // get a connection per database; the others qualify table names with it.
        $database = $table->database !== null && $profile->type->databaseBoundConnections() ? $table->database : null;

        return $this->connections->connection($this->configs->fromProfile($profile), $database);
    }
}
