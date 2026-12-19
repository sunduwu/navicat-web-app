<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\ResultColumn;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;
use Closure;
use PDOException;

/**
 * The object editor for PostgreSQL (ObjectEditorInterface), used by PostgreSqlDriver.
 */
trait PostgreSqlObjectEditing
{
    /**
     * Definitions are read with search_path set to pg_catalog, so every name in them
     * (the object's, its table's, the relations a view reads) comes out schema-qualified.
     */
    public function readObjectDefinition(ObjectReference $object): ?string
    {
        $schema = $object->schema ?? $this->currentSchema;

        return $this->withCatalogSearchPath(function () use ($object, $schema): ?string {
            switch ($object->kind) {
                case DatabaseObjectType::View:
                case DatabaseObjectType::MaterializedView:
                    $rows = $this->select(
                        "SELECT quote_ident(n.nspname) || '.' || quote_ident(c.relname) AS name,
                                array_to_string(c.reloptions, ', ') AS options,
                                c.relispopulated AS populated,
                                pg_get_viewdef(c.oid, true) AS body
                         FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                         WHERE n.nspname = ? AND c.relname = ? AND c.relkind = ?",
                        [$schema, $object->name, $object->kind === DatabaseObjectType::MaterializedView ? 'm' : 'v'],
                    );

                    if ($rows === []) {
                        return null;
                    }

                    $row = $rows[0];
                    $materialized = $object->kind === DatabaseObjectType::MaterializedView;
                    $options = is_string($row['options']) && $row['options'] !== '' ? ' WITH ('.$row['options'].')' : '';
                    $body = rtrim(rtrim((string) $row['body']), ';');

                    return ($materialized ? 'CREATE MATERIALIZED VIEW ' : 'CREATE OR REPLACE VIEW ')
                        .$row['name'].$options." AS\n".$body
                        // Only a definite "not populated": CockroachDB reports NULL for every view.
                        .($materialized && in_array($row['populated'], [false, 'f', 0, '0'], true) ? "\nWITH NO DATA" : '');

                case DatabaseObjectType::Function:
                case DatabaseObjectType::Procedure:
                    $oid = $this->routineOid($object);

                    return $oid === null ? null : (string) ($this->select('SELECT pg_get_functiondef(CAST(? AS oid)) AS definition', [$oid])[0]['definition'] ?? '');

                case DatabaseObjectType::Trigger:
                    $rows = $this->select(
                        'SELECT pg_get_triggerdef(t.oid, true) AS definition
                         FROM pg_trigger t
                         JOIN pg_class c ON c.oid = t.tgrelid
                         JOIN pg_namespace n ON n.oid = c.relnamespace
                         WHERE n.nspname = ? AND c.relname = ? AND t.tgname = ? AND NOT t.tgisinternal',
                        [$schema, (string) $object->table, $object->name],
                    );

                    return $rows === [] ? null : (string) $rows[0]['definition'];

                default:
                    return null;
            }
        });
    }

    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        $routine = $existing !== null && $this->isRoutine($existing);
        $identity = $routine ? $this->identityArguments($existing) : null;
        $plan = $this->objectPlanner()->planSave($existing, $currentDefinition, $target, $head, $identity, $routine ? $this->routineOid($existing) : null);

        if ($head->kind !== DatabaseObjectType::Trigger) {
            if ($existing?->kind === DatabaseObjectType::View && $plan->path === 'drop_create' && $this->viewHasTriggersOrRules($existing)) {
                throw new SchemaChangeRejectedException('This view has triggers or rules, which would be dropped with it. Write CREATE OR REPLACE VIEW to keep them.', 'unsupported_change');
            }

            return $plan;
        }

        // Trigger names are per table: CREATE OR REPLACE would silently overwrite this one.
        if (($existing === null || $existing->name !== $target->name) && $this->objectExists($target)) {
            throw new SchemaChangeRejectedException(sprintf('A trigger named “%s” already exists on “%s”.', $target->name, (string) $target->table), 'object_exists');
        }

        return $existing === null ? $plan : $this->objectPlanner()->keepTriggerState($plan, $existing, $this->triggerState($existing));
    }

    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan
    {
        $identity = $this->isRoutine($object) ? $this->identityArguments($object) : null;

        return $this->objectPlanner()->planAction($object, $action, $newName, $identity);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        return $this->objectPlanner()->planMaintenance(new TableReference($table->name, $table->schema ?? $this->currentSchema, $table->database), $action);
    }

    /**
     * IN, OUT and INOUT parameters in order. The output columns of RETURNS TABLE are
     * not parameters (they come back as the result set); VARIADIC is not supported.
     */
    public function routineParameters(ObjectReference $routine): array
    {
        $oid = $this->isRoutine($routine) ? $this->routineOid($routine) : null;

        if ($oid === null) {
            throw new SchemaChangeRejectedException(sprintf('The %s "%s" no longer exists, or more than one has that name.', $routine->kind->value, $routine->name), 'schema_stale');
        }

        $rows = $this->select(
            "SELECT u.i AS position, format_type(u.t, NULL) AS type,
                    COALESCE(p.proargmodes[u.i]::text, 'i') AS mode, p.proargnames[u.i] AS name
             FROM pg_proc p, unnest(COALESCE(p.proallargtypes, p.proargtypes::oid[])) WITH ORDINALITY AS u(t, i)
             WHERE p.oid = CAST(? AS oid)
             ORDER BY u.i",
            [$oid],
        );
        $parameters = [];

        foreach ($rows as $row) {
            $mode = match ((string) $row['mode']) {
                'i' => 'IN',
                'o' => 'OUT',
                'b' => 'INOUT',
                't' => null,
                default => throw new SchemaChangeRejectedException('Routines with VARIADIC parameters cannot be run here; call them from the SQL editor.', 'unsupported_change'),
            };

            if ($mode !== null) {
                $parameters[] = new RoutineParameter(
                    (int) $row['position'],
                    is_string($row['name']) && $row['name'] !== '' ? $row['name'] : null,
                    $mode,
                    (string) $row['type'],
                );
            }
        }

        return $parameters;
    }

    /**
     * Functions: SELECT * FROM f(args); procedures: CALL p(args), whose row holds the
     * OUT and INOUT values. Every argument is bound and cast to its parameter's type.
     */
    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult
    {
        $parameters = $this->routineParameters($routine);
        self::assertRoutineArguments($parameters, $arguments);
        $qualified = $this->quoteIdentifier($routine->schema ?? $this->currentSchema).'.'.$this->quoteIdentifier($routine->name);
        $rowOptions = new QueryOptions(maxRows: $maxRows, timeoutSeconds: $options->timeoutSeconds, readOnly: $options->readOnly);
        $started = hrtime(true);
        $function = $routine->kind === DatabaseObjectType::Function;
        $expressions = [];

        foreach ($parameters as $parameter) {
            if ($parameter->takesValue()) {
                $expressions[] = 'CAST(? AS '.$parameter->type.')';
            } elseif (! $function) {
                $expressions[] = 'CAST(NULL AS '.$parameter->type.')';
            }
        }

        $call = sprintf($function ? 'SELECT * FROM %s(%s)' : 'CALL %s(%s)', $qualified, implode(', ', $expressions));
        $result = $this->executeQuery($call, $arguments, $rowOptions);

        if ($function) {
            return new RoutineRunResult([$result], [], $this->elapsedMs($started), $call);
        }

        $outValues = [];
        $row = $result->rows[0] ?? [];

        foreach ($result->columns as $index => $column) {
            /** @var ResultColumn $column */
            $outValues[$column->name] = self::routineValue($row[$index] ?? null);
        }

        return new RoutineRunResult([], $outValues, $this->elapsedMs($started), $call);
    }

    public function objectEditorInfo(): array
    {
        $kinds = ['view', 'materialized_view', 'function', 'trigger'];

        if ($this->versionNum === 0 || $this->versionNum >= 110000) {
            $kinds[] = 'procedure';
        }

        return [
            'kinds' => $kinds,
            'rename' => $kinds,
            'triggerToggle' => true,
            'maintenance' => ['analyze', 'vacuum'],
            'definerClause' => false,
        ];
    }

    public function objectExists(ObjectReference $object): bool
    {
        $schema = $object->schema ?? $this->currentSchema;
        $rows = match ($object->kind) {
            DatabaseObjectType::View, DatabaseObjectType::MaterializedView => $this->select(
                'SELECT 1 AS found FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ? AND c.relkind = ?',
                [$schema, $object->name, $object->kind === DatabaseObjectType::MaterializedView ? 'm' : 'v'],
            ),
            DatabaseObjectType::Function, DatabaseObjectType::Procedure => $this->select(
                "SELECT 1 AS found FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = ? AND p.proname = ? AND {$this->routineKindExpression()} = ?",
                [$schema, $object->name, $object->kind === DatabaseObjectType::Procedure ? 'p' : 'f'],
            ),
            DatabaseObjectType::Trigger => $this->select(
                'SELECT 1 AS found FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = ? AND c.relname = ? AND t.tgname = ? AND NOT t.tgisinternal',
                [$schema, (string) $object->table, $object->name],
            ),
            default => [],
        };

        return $rows !== [];
    }

    protected function routineVersions(ObjectReference $routine): array
    {
        if (! $this->isRoutine($routine)) {
            return [];
        }

        $rows = $this->select(
            'SELECT p.oid::text AS oid, p.xmin::text AS version FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = ? AND p.proname = ?',
            [$routine->schema ?? $this->currentSchema, $routine->name],
        );

        return array_map(strval(...), array_column($rows, 'version', 'oid'));
    }

    private function viewHasTriggersOrRules(ObjectReference $view): bool
    {
        return $this->select(
            "SELECT 1 AS found FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind = 'v'
               AND (EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = c.oid AND NOT t.tgisinternal)
                 OR EXISTS (SELECT 1 FROM pg_rewrite r WHERE r.ev_class = c.oid AND r.rulename <> '_RETURN'))",
            [$view->schema ?? $this->currentSchema, $view->name],
        ) !== [];
    }

    /**
     * pg_trigger.tgenabled: O (fires normally), D (disabled), R (replica) or A (always).
     */
    private function triggerState(ObjectReference $trigger): string
    {
        $rows = $this->select(
            'SELECT t.tgenabled::text AS state FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND t.tgname = ? AND NOT t.tgisinternal',
            [$trigger->schema ?? $this->currentSchema, (string) $trigger->table, $trigger->name],
        );

        return (string) ($rows[0]['state'] ?? 'O');
    }

    private function objectPlanner(): PostgreSqlObjectPlanner
    {
        return new PostgreSqlObjectPlanner(fn (string $identifier): string => $this->quoteIdentifier($identifier));
    }

    private function isRoutine(ObjectReference $object): bool
    {
        return $object->kind === DatabaseObjectType::Function || $object->kind === DatabaseObjectType::Procedure;
    }

    /**
     * The routine's oid: its lookup name when given (the explorer's specific name), else
     * the only routine of that kind and name in the schema.
     */
    protected function routineOid(ObjectReference $routine): ?string
    {
        $lookup = $routine->lookupName;

        if ($lookup !== null && (preg_match('/^\d{1,10}$/', $lookup) !== 1 || (int) $lookup > 4294967295)) {
            return null;
        }

        $rows = $this->select(
            "SELECT p.oid::text AS oid FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = ? AND p.proname = ? AND {$this->routineKindExpression()} = ?"
             .($lookup !== null ? ' AND p.oid = CAST(? AS oid)' : ''),
            [
                $routine->schema ?? $this->currentSchema,
                $routine->name,
                $routine->kind === DatabaseObjectType::Procedure ? 'p' : 'f',
                ...($lookup !== null ? [$lookup] : []),
            ],
        );

        return count($rows) === 1 ? (string) $rows[0]['oid'] : null;
    }

    /**
     * @throws SchemaChangeRejectedException schema_stale when the routine no longer exists
     */
    private function identityArguments(ObjectReference $routine): string
    {
        $oid = $this->routineOid($routine);

        if ($oid === null) {
            throw new SchemaChangeRejectedException(sprintf('The %s "%s" no longer exists, or more than one has that name.', $routine->kind->value, $routine->name), 'schema_stale');
        }

        return (string) ($this->select('SELECT pg_get_function_identity_arguments(CAST(? AS oid)) AS arguments', [$oid])[0]['arguments'] ?? '');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function withCatalogSearchPath(Closure $read): mixed
    {
        $pdo = $this->pdo();
        $own = ! $pdo->inTransaction();

        try {
            $pdo->exec($own ? 'BEGIN READ ONLY' : 'SAVEPOINT dbstudio_read');
            $pdo->exec('SET LOCAL search_path TO pg_catalog');
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        try {
            return $read();
        } finally {
            try {
                if ($own) {
                    $pdo->exec('ROLLBACK');
                } else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT dbstudio_read');
                    $pdo->exec('RELEASE SAVEPOINT dbstudio_read');
                }
            } catch (PDOException) {
                // The read's own error, if any, is the one to report.
            }
        }
    }
}
