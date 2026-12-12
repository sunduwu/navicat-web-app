<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;
use PDOException;

/**
 * The object editor for MySQL and MariaDB (ObjectEditorInterface), used by MySqlDriver.
 */
trait MySqlObjectEditing
{
    /**
     * The engine's own CREATE statement (SHOW CREATE …), DEFINER included. An empty
     * string when the object exists but the account may not read its body.
     */
    public function readObjectDefinition(ObjectReference $object): ?string
    {
        $database = $this->objectDatabase($object);

        if (! $this->objectExists($object)) {
            return null;
        }

        if ($object->kind === DatabaseObjectType::Procedure || $object->kind === DatabaseObjectType::Function) {
            return $this->getRoutineDefinition($database, null, $object->kind, $object->name);
        }

        [$keyword, $column] = match ($object->kind) {
            DatabaseObjectType::View => ['VIEW', 'Create View'],
            DatabaseObjectType::Trigger => ['TRIGGER', 'SQL Original Statement'],
            default => [null, null],
        };

        if ($keyword === null) {
            return null;
        }

        try {
            // Identifiers are quoted (SHOW cannot take bound parameters).
            $rows = $this->select("SHOW CREATE {$keyword} ".$this->quoteIdentifier($database).'.'.$this->quoteIdentifier($object->name));
        } catch (QueryTimeoutException $exception) {
            throw $exception;
        } catch (QueryExecutionException) {
            return '';
        }

        $create = $rows[0][$column] ?? null;

        return is_string($create) ? $create : '';
    }

    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        if ($existing !== null && $currentDefinition === '') {
            throw new SchemaChangeRejectedException('Your account cannot read this object\'s definition, so it cannot be saved safely (the original could not be restored).', 'unsupported_change');
        }

        if ($head->kind === DatabaseObjectType::Trigger && ! $this->mayUseDefiner($head->definer)) {
            throw new SchemaChangeRejectedException(sprintf(
                'The trigger names DEFINER=%s, which your account may not set (it needs SUPER, SET_USER_ID or SET_ANY_DEFINER). Remove the DEFINER clause or write DEFINER=CURRENT_USER.',
                (string) $head->definer,
            ), 'definer_not_allowed');
        }

        $plan = $this->objectPlanner()->planSave($existing, $currentDefinition, $target, $head);

        if ($existing === null || $plan->restore === []) {
            return $plan;
        }

        // Call 1: never drop an object that could not be created again as it was.
        $definer = MySqlObjectPlanner::unrestorableDefiner((string) $currentDefinition, $this->type(), $this->mayUseDefiner(...));

        if ($definer !== null) {
            throw new SchemaChangeRejectedException(sprintf(
                'The object belongs to DEFINER=%s, which your account may not set, so it could not be restored if the save failed. Edit it with that account or one that may set another definer.',
                $definer,
            ), 'definer_not_allowed');
        }

        return $plan->withSession($this->objectSessionVariables($existing));
    }

    /**
     * Runs with the object's database as the session's default database, so an
     * unqualified name in the user's statement lands where the editor shows it. The
     * previous default database is selected again afterwards (MySQL cannot unselect
     * one: a session that had none keeps this one).
     */
    public function applyObjectPlan(ObjectSavePlan $plan, ObjectReference $target, QueryOptions $options): ObjectApplyResult
    {
        $database = $this->objectDatabase($target);
        [$previous, $mode, $collation] = $this->objectSession($options);

        try {
            $this->enterObjectSession($plan, $target);

            return parent::applyObjectPlan($plan, $target, $options);
        } finally {
            $this->leaveObjectSession(
                $previous !== $database ? $previous : null,
                $plan->session === [] ? null : $mode,
                $plan->session === [] ? null : $collation,
            );
        }
    }

    protected function enterObjectSession(ObjectSavePlan $plan, ObjectReference $target): void
    {
        try {
            $this->pdo()->exec('USE '.$this->quoteIdentifier($this->objectDatabase($target)));

            foreach ($plan->session as $variable => $value) {
                $this->pdo()->exec('SET SESSION '.$variable.' = '.$this->pdo()->quote($value));
            }
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    /**
     * @return array{?string, string, string} Default database, sql_mode, collation_connection.
     */
    private function objectSession(QueryOptions $options): array
    {
        try {
            $row = $this->firstRow('SELECT DATABASE(), @@SESSION.sql_mode, @@SESSION.collation_connection') ?? [];
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        }

        $text = static fn (int $index): string => is_string($row[$index] ?? null) ? $row[$index] : '';

        return [$text(0) === '' ? null : $text(0), $text(1), $text(2)];
    }

    private function leaveObjectSession(?string $database, ?string $mode, ?string $collation): void
    {
        if (! $this->isConnected()) {
            return;
        }

        $pdo = $this->pdo();

        if ($mode !== null) {
            try {
                $pdo->exec('SET SESSION sql_mode = '.$pdo->quote($mode));
                $pdo->exec('SET SESSION collation_connection = '.$pdo->quote((string) $collation));
            } catch (PDOException) {
                // The session's settings are unknown now: do not reuse it.
                $this->disconnect();

                return;
            }
        }

        if ($database !== null) {
            try {
                $pdo->exec('USE '.$this->quoteIdentifier($database));
            } catch (PDOException) {
                // The database may have been dropped meanwhile; the outcome is what matters.
            }
        }
    }

    /**
     * MySQL stores with each routine and trigger the sql_mode it was created under, and
     * runs its body with it (|| is OR or a concatenation, "…" a string or a name). The
     * object is created again under the same one. Views only keep the collation.
     *
     * @return array<string, string>
     */
    private function objectSessionVariables(ObjectReference $object): array
    {
        $database = $this->objectDatabase($object);
        $rows = match ($object->kind) {
            DatabaseObjectType::View => $this->select(
                'SELECT COLLATION_CONNECTION AS collation FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $object->name],
            ),
            DatabaseObjectType::Trigger => $this->select(
                'SELECT SQL_MODE AS mode, COLLATION_CONNECTION AS collation FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?',
                [$database, $object->name],
            ),
            default => $this->select(
                'SELECT SQL_MODE AS mode, COLLATION_CONNECTION AS collation FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_NAME = ? AND ROUTINE_TYPE = ?',
                [$database, $object->name, strtoupper($object->kind->value)],
            ),
        };
        $row = $rows[0] ?? [];
        $variables = [];

        if (is_string($row['mode'] ?? null)) {
            $variables['sql_mode'] = $row['mode'];
        }

        if (is_string($row['collation'] ?? null) && $row['collation'] !== '') {
            $variables['collation_connection'] = $row['collation'];
        }

        return $variables;
    }

    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan
    {
        return $this->objectPlanner()->planAction(new ObjectReference($this->objectDatabase($object), null, $object->kind, $object->name, $object->table), $action, $newName);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        return $this->objectPlanner()->planMaintenance(new TableReference($table->name, null, $this->databaseOf($table)), $action);
    }

    public function routineParameters(ObjectReference $routine): array
    {
        if (($routine->kind !== DatabaseObjectType::Procedure && $routine->kind !== DatabaseObjectType::Function) || ! $this->objectExists($routine)) {
            throw new SchemaChangeRejectedException(sprintf('The %s "%s" no longer exists.', $routine->kind->value, $routine->name), 'schema_stale');
        }

        $rows = $this->select(
            'SELECT ORDINAL_POSITION AS position, PARAMETER_MODE AS mode, PARAMETER_NAME AS name, DTD_IDENTIFIER AS type
             FROM information_schema.PARAMETERS
             WHERE SPECIFIC_SCHEMA = ? AND SPECIFIC_NAME = ? AND ROUTINE_TYPE = ? AND ORDINAL_POSITION > 0
             ORDER BY ORDINAL_POSITION',
            [$this->objectDatabase($routine), $routine->name, strtoupper($routine->kind->value)],
        );

        return array_map(static fn (array $row): RoutineParameter => new RoutineParameter(
            (int) $row['position'],
            is_string($row['name']) ? $row['name'] : null,
            is_string($row['mode']) ? strtoupper($row['mode']) : 'IN',
            (string) $row['type'],
        ), $rows);
    }

    /**
     * A function is called in a SELECT. A procedure's OUT and INOUT parameters go
     * through session variables @dbs_p<position>; every result set the procedure
     * returns is read (up to $maxResultSets). Arguments are bound, never interpolated.
     */
    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult
    {
        $parameters = $this->routineParameters($routine);
        self::assertRoutineArguments($parameters, $arguments);
        $qualified = $this->quoteIdentifier($this->objectDatabase($routine)).'.'.$this->quoteIdentifier($routine->name);
        $rowOptions = new QueryOptions(maxRows: $maxRows, timeoutSeconds: $options->timeoutSeconds, readOnly: $options->readOnly);
        $started = hrtime(true);

        if ($routine->kind === DatabaseObjectType::Function) {
            $call = sprintf('SELECT %s(%s) AS %s', $qualified, implode(', ', array_fill(0, count($arguments), '?')), $this->quoteIdentifier($routine->name));

            return new RoutineRunResult([$this->executeQuery($call, $arguments, $rowOptions)], [], $this->elapsedMs($started), $call);
        }

        $placeholders = [];
        $bindings = [];
        $variables = [];
        $next = 0;

        foreach ($parameters as $parameter) {
            if ($parameter->mode === 'IN') {
                $placeholders[] = '?';
                $bindings[] = $arguments[$next++];

                continue;
            }

            $variable = '@dbs_p'.$parameter->position;
            $variables[$parameter->name ?? 'p'.$parameter->position] = [$variable, $parameter->mode === 'INOUT' ? $arguments[$next++] : null];
            $placeholders[] = $variable;
        }

        $call = sprintf('CALL %s(%s)', $qualified, implode(', ', $placeholders));
        $pdo = $this->pdo();
        $succeeded = false;

        try {
            $this->beginStatement($options);

            foreach ($variables as [$variable, $value]) {
                $set = $pdo->prepare("SET {$variable} = ?");
                $this->bind($set, [$value]);
                $set->execute();
                $set->closeCursor();
            }

            $statement = $pdo->prepare($call);
            $this->bind($statement, $bindings);
            $statement->execute();
            $sets = [];
            $omitted = false;

            do {
                if ($statement->columnCount() === 0) {
                    continue;
                }

                if (count($sets) >= $maxResultSets) {
                    $omitted = true;

                    continue;
                }

                $sets[] = $this->readRowset($statement, $rowOptions, $started);
            } while ($statement->nextRowset());

            $statement->closeCursor();
            $outValues = [];

            if ($variables !== []) {
                $row = $this->firstRow('SELECT '.implode(', ', array_column($variables, 0))) ?? [];
                $index = 0;

                foreach (array_keys($variables) as $name) {
                    $outValues[$name] = self::routineValue($row[$index++] ?? null);
                }
            }

            $succeeded = true;

            return new RoutineRunResult($sets, $outValues, $this->elapsedMs($started), $call, $omitted);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        } finally {
            $this->safelyEndStatement($options, $succeeded);
        }
    }

    public function objectEditorInfo(): array
    {
        return [
            'kinds' => ['view', 'procedure', 'function', 'trigger'],
            'rename' => ['view'],
            'triggerToggle' => false,
            'maintenance' => ['analyze', 'optimize'],
            'definerClause' => true,
        ];
    }

    public function objectExists(ObjectReference $object): bool
    {
        $database = $this->objectDatabase($object);
        $rows = match ($object->kind) {
            DatabaseObjectType::View => $this->select(
                'SELECT 1 AS found FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$database, $object->name],
            ),
            DatabaseObjectType::Procedure, DatabaseObjectType::Function => $this->select(
                'SELECT 1 AS found FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_NAME = ? AND ROUTINE_TYPE = ?',
                [$database, $object->name, strtoupper($object->kind->value)],
            ),
            DatabaseObjectType::Trigger => $this->select(
                'SELECT 1 AS found FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?'
                .($object->table !== null ? ' AND EVENT_OBJECT_TABLE = ?' : ''),
                [$database, $object->name, ...($object->table !== null ? [$object->table] : [])],
            ),
            default => [],
        };

        return $rows !== [];
    }

    private function objectPlanner(): MySqlObjectPlanner
    {
        return new MySqlObjectPlanner(
            fn (string $identifier): string => $this->quoteIdentifier($identifier),
            MySqlObjectPlanner::tempName(...),
        );
    }

    private function objectDatabase(ObjectReference $object): string
    {
        $database = $object->database !== '' ? $object->database : ($this->config->database ?? '');

        if ($database === '') {
            throw new ConnectionFailedException('A database must be selected to edit an object.');
        }

        return $database;
    }

    /**
     * "5.5.5-10.6.4-MariaDB" (the replication prefix some servers send) is 10.6.4.
     */
    private static function mariaDbVersion(string $version): string
    {
        return preg_match('/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $version, $match) === 1 ? $match[1] : '0';
    }

    /**
     * Call 1: a DEFINER other than the account itself needs a privilege that allows it.
     * Checked before anything runs, because a trigger save drops the original first.
     */
    private function mayUseDefiner(?string $definer): bool
    {
        if ($definer === null || strtoupper($definer) === 'CURRENT_USER') {
            return true;
        }

        $current = $this->firstRow('SELECT CURRENT_USER()')[0] ?? '';
        $grants = array_map(
            static fn (array $row): string => (string) (array_values($row)[0] ?? ''),
            $this->select('SHOW GRANTS'),
        );

        return MySqlObjectPlanner::definerAllowed($definer, is_string($current) ? $current : '', $grants, $this->isMariaDb ? self::mariaDbVersion((string) $this->serverVersion()) : null);
    }
}
