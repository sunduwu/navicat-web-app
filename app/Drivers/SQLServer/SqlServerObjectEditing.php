<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;

/**
 * The object editor for SQL Server (ObjectEditorInterface), used by SqlServerDriver.
 * Objects of the connection's database: views, procedures, functions (scalar and
 * table-valued) and DML triggers, as their stored CREATE text (sys.sql_modules).
 */
trait SqlServerObjectEditing
{
    public function readObjectDefinition(ObjectReference $object): ?string
    {
        $row = $this->objectRow($object, 'm.definition, CASE WHEN m.object_id IS NULL THEN 0 ELSE 1 END AS has_module');

        return $row === null ? null : $this->moduleText($row);
    }

    public function objectExists(ObjectReference $object): bool
    {
        return $this->objectRow($object, 'o.object_id') !== null;
    }

    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        $disabled = $existing?->kind === DatabaseObjectType::Trigger
            && (int) ($this->objectRow($existing, 't.is_disabled')['is_disabled'] ?? 0) === 1;

        if ($head->kind === DatabaseObjectType::Trigger && ($existing === null || $existing->name !== $target->name) && $this->objectExists($target)) {
            throw new SchemaChangeRejectedException(sprintf('A trigger named “%s” already exists on “%s”.', $target->name, (string) $target->table), 'object_exists');
        }

        return $this->objectPlanner()->planSave($existing, $currentDefinition, $target, $head, triggerDisabled: $disabled);
    }

    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan
    {
        return $this->objectPlanner()->planAction($object, $action, $newName);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        return $this->objectPlanner()->planMaintenance(new TableReference($table->name, $table->schema ?? $this->currentSchema, $table->database), $action);
    }

    /**
     * Parameters in order. OUTPUT parameters also take a value in T-SQL, so they are INOUT.
     */
    public function routineParameters(ObjectReference $routine): array
    {
        $id = $this->routineId($routine);
        $rows = $this->select(
            'SELECT p.parameter_id, p.name, t.name AS type_name, p.max_length, p.precision, p.scale, p.is_output, t.is_table_type
             FROM sys.parameters p JOIN sys.types t ON t.user_type_id = p.user_type_id
             WHERE p.object_id = ? AND p.parameter_id > 0
             ORDER BY p.parameter_id',
            [$id],
        );
        $parameters = [];

        foreach ($rows as $row) {
            if ((int) $row['is_table_type'] === 1) {
                throw new SchemaChangeRejectedException('Routines with table-valued parameters cannot be run here; call them from the SQL editor.', 'unsupported_change');
            }

            [$type] = $this->describeType(strtolower((string) $row['type_name']), (int) $row['max_length'], (int) $row['precision'], (int) $row['scale']);
            $parameters[] = new RoutineParameter(
                (int) $row['parameter_id'],
                ltrim((string) $row['name'], '@'),
                (int) $row['is_output'] === 1 ? 'INOUT' : 'IN',
                $this->isSystemType((string) $row['type_name']) ? $type : $this->quoteIdentifier((string) $row['type_name']),
            );
        }

        return $parameters;
    }

    /**
     * One batch: every argument is bound to a declared variable of its parameter's type.
     * Procedures: EXEC … @p = @v OUTPUT, then a SELECT of the OUTPUT variables (the last
     * result set). Scalar functions: SELECT f(…); table-valued: SELECT * FROM f(…).
     */
    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult
    {
        $parameters = $this->routineParameters($routine);
        self::assertRoutineArguments($parameters, $arguments);
        $id = $this->routineId($routine);
        $type = trim((string) ($this->select('SELECT type FROM sys.objects WHERE object_id = ?', [$id])[0]['type'] ?? ''));
        $qualified = $this->quoteIdentifier($routine->schema ?? $this->currentSchema).'.'.$this->quoteIdentifier($routine->name);
        $declarations = [];
        $passed = [];
        $outputs = [];

        foreach ($parameters as $index => $parameter) {
            $variable = '@dbs_arg'.($index + 1);
            $declarations[] = sprintf('DECLARE %s %s = ?;', $variable, $parameter->type);

            if ($routine->kind === DatabaseObjectType::Procedure) {
                $passed[] = sprintf('@%s = %s%s', (string) $parameter->name, $variable, $parameter->mode === 'INOUT' ? ' OUTPUT' : '');

                if ($parameter->mode === 'INOUT') {
                    $outputs[] = sprintf('%s AS %s', $variable, $this->quoteIdentifier((string) $parameter->name));
                }
            } else {
                $passed[] = $variable;
            }
        }

        $call = implode("\n", [
            ...$declarations,
            match (true) {
                $routine->kind === DatabaseObjectType::Procedure => trim(sprintf('EXEC %s %s;', $qualified, implode(', ', $passed))),
                in_array($type, ['IF', 'TF', 'FT'], true) => sprintf('SELECT * FROM %s(%s);', $qualified, implode(', ', $passed)),
                default => sprintf('SELECT %s(%s) AS %s;', $qualified, implode(', ', $passed), $this->quoteIdentifier($routine->name)),
            },
            ...($outputs === [] ? [] : ['SELECT '.implode(', ', $outputs).';']),
        ]);
        $started = hrtime(true);
        $result = $this->executeQuery($call, $arguments, new QueryOptions(maxRows: $maxRows, timeoutSeconds: $options->timeoutSeconds, readOnly: $options->readOnly));
        $sets = array_values(array_filter(
            [new QueryResult($result->columns, $result->rows, $result->executionTimeMs, null, $result->truncated, null, $result->messages), ...$result->moreResults],
            static fn (QueryResult $set): bool => $set->hasResultSet(),
        ));
        $outValues = [];

        if ($outputs !== [] && $sets !== []) {
            $last = array_pop($sets);

            foreach ($last->columns as $index => $column) {
                $outValues[$column->name] = self::routineValue($last->rows[0][$index] ?? null);
            }
        }

        return new RoutineRunResult(array_slice($sets, 0, $maxResultSets), $outValues, $this->elapsedMs($started), $call, count($sets) > $maxResultSets);
    }

    public function objectEditorInfo(): array
    {
        return [
            'kinds' => ['view', 'procedure', 'function', 'trigger'],
            'rename' => [],
            'triggerToggle' => true,
            'maintenance' => ['analyze', 'optimize'],
            'definerClause' => false,
        ];
    }

    /**
     * object_id => modify_date of the routines with this name (one: no overloads).
     */
    protected function routineVersions(ObjectReference $routine): array
    {
        if ($routine->kind !== DatabaseObjectType::Procedure && $routine->kind !== DatabaseObjectType::Function) {
            return [];
        }

        $rows = $this->select(
            "SELECT CAST(o.object_id AS nvarchar(20)) AS id, CONVERT(nvarchar(30), o.modify_date, 126) AS version
             FROM sys.objects o JOIN sys.schemas s ON s.schema_id = o.schema_id
             WHERE s.name = ? AND o.name = ? AND o.type IN {$this->objectTypes($routine->kind)}",
            [$routine->schema ?? $this->currentSchema, $routine->name],
        );

        return array_map(strval(...), array_column($rows, 'version', 'id'));
    }

    private function objectPlanner(): SqlServerObjectPlanner
    {
        return new SqlServerObjectPlanner(fn (string $identifier): string => $this->quoteIdentifier($identifier), $this->currentSchema);
    }

    /**
     * The catalog row of an object of this kind (a trigger: on its table), or null.
     *
     * @return array<string, mixed>|null
     */
    private function objectRow(ObjectReference $object, string $columns): ?array
    {
        $schema = $object->schema ?? $this->currentSchema;
        $trigger = $object->kind === DatabaseObjectType::Trigger;
        $types = $this->objectTypes($object->kind);

        if ($types === null) {
            return null;
        }

        $lookup = $object->lookupName !== null && preg_match('/^-?\d{1,10}$/', $object->lookupName) === 1 ? (int) $object->lookupName : null;
        $rows = $this->select(
            "SELECT {$columns}
             FROM sys.objects o
             JOIN sys.schemas s ON s.schema_id = o.schema_id
             LEFT JOIN sys.sql_modules m ON m.object_id = o.object_id
             LEFT JOIN sys.triggers t ON t.object_id = o.object_id
             WHERE s.name = ? AND o.name = ? AND o.type IN {$types}"
             .($trigger ? ' AND o.parent_object_id = OBJECT_ID(?)' : '')
             .($lookup !== null ? ' AND o.object_id = ?' : ''),
            [
                $schema,
                $object->name,
                ...($trigger ? [$this->quoteIdentifier($schema).'.'.$this->quoteIdentifier((string) $object->table)] : []),
                ...($lookup !== null ? [$lookup] : []),
            ],
        );

        return $rows[0] ?? null;
    }

    private function objectTypes(DatabaseObjectType $kind): ?string
    {
        return match ($kind) {
            DatabaseObjectType::View => "('V')",
            DatabaseObjectType::Procedure => "('P')",
            DatabaseObjectType::Function => "('FN', 'IF', 'TF')",
            DatabaseObjectType::Trigger => "('TR')",
            default => null,
        };
    }

    /**
     * @throws SchemaChangeRejectedException schema_stale when the routine no longer exists
     */
    private function routineId(ObjectReference $routine): int
    {
        $id = $routine->kind === DatabaseObjectType::Procedure || $routine->kind === DatabaseObjectType::Function
            ? $this->objectRow($routine, 'o.object_id')['object_id'] ?? null
            : null;

        if (! is_numeric($id)) {
            throw new SchemaChangeRejectedException(sprintf('The %s "%s" no longer exists.', $routine->kind->value, $routine->name), 'schema_stale');
        }

        return (int) $id;
    }

    private function isSystemType(string $name): bool
    {
        return preg_match('/^[a-z0-9_]+$/', $name) === 1 && (int) ($this->select('SELECT COUNT(*) AS n FROM sys.types WHERE name = ? AND is_user_defined = 0', [$name])[0]['n'] ?? 0) > 0;
    }
}
