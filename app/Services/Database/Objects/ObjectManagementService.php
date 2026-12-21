<?php

declare(strict_types=1);

namespace App\Services\Database\Objects;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\ObjectEditorInterface;
use App\Contracts\Database\SchemaEditorInterface;
use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Editor\ScriptRun;
use App\Data\Database\Editor\StatementOutcome;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Enums\Permission;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\DataRequestRejectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseMetadataService;
use App\Services\Database\MetadataCache;
use App\Services\Database\QueryHistoryService;
use App\Support\Sql\CreateStatementHead;
use App\Support\Sql\CreateStatementParser;
use App\Support\Sql\SqlStatement;
use Illuminate\Support\Str;
use Throwable;

/**
 * The object editor (Phase 6B): views, materialized views, procedures, functions and
 * triggers edited as their CREATE statement, routines run with bound arguments, and
 * table maintenance.
 *
 * - The statement must be one CREATE of the edited kind (CreateStatementParser) before
 *   any driver is asked anything about it.
 * - The editor sends back the version (sha256 of the definition) it loaded; an object
 *   changed since is refused (schema_stale). Apply re-plans and refuses a plan that
 *   differs from the preview (preview_mismatch).
 * - Audit entries carry the statement's sha256, never its text or a routine's arguments;
 *   history records a routine call with placeholders only.
 *
 * Callers authorize the profile ("use") and the permissions of the operation.
 */
final class ObjectManagementService
{
    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseMetadataService $metadata,
        private readonly ConnectionConfigFactory $configs,
        private readonly MetadataCache $cache,
        private readonly AuditLogger $audit,
        private readonly QueryHistoryService $history,
        private readonly EditorLimits $limits,
    ) {}

    /**
     * The object's definition and version, the engine's editor info, and a routine's
     * parameters (null when it has none the runner can pass). Without a name: info only.
     *
     * @return array{definition: ?string, version: ?string, info: array<string, mixed>, parameters: list<RoutineParameter>|null}
     *
     * @throws DatabaseDriverException
     */
    public function read(User $user, ConnectionProfile $profile, ObjectReference $location): array
    {
        [$driver, $location] = $this->open($user, $profile, $location);
        $info = $driver->objectEditorInfo();

        if ($location->name === '') {
            return ['definition' => null, 'version' => null, 'info' => $info, 'parameters' => null];
        }

        $definition = $this->current($driver, $location);
        $parameters = null;

        if ($this->isRoutine($location)) {
            try {
                $parameters = $driver->routineParameters($location);
            } catch (SchemaChangeRejectedException) {
                // Not runnable here (e.g. VARIADIC); the definition is still shown.
            }
        }

        return ['definition' => $definition, 'version' => self::version($definition), 'info' => $info, 'parameters' => $parameters];
    }

    /**
     * @param  ObjectReference  $location  The edited object, or (name '') where a new one goes.
     *
     * @throws DatabaseDriverException
     */
    public function preview(User $user, ConnectionProfile $profile, ObjectReference $location, string $statement, ?string $baseVersion): ObjectSavePlan
    {
        [$driver, $location] = $this->open($user, $profile, $location);

        return $this->plan($driver, $profile, $location, $statement, $baseVersion)['plan'];
    }

    /**
     * @return array{result: ObjectApplyResult, object: ObjectReference, definition: ?string}
     *
     * @throws DatabaseDriverException
     */
    public function apply(User $user, ConnectionProfile $profile, ObjectReference $location, string $statement, ?string $baseVersion, string $planHash): array
    {
        [$driver, $location] = $this->open($user, $profile, $location);
        ['plan' => $plan, 'target' => $target, 'head' => $head] = $this->plan($driver, $profile, $location, $statement, $baseVersion);

        if (! hash_equals($plan->hash(), $planHash)) {
            throw new SchemaChangeRejectedException('The statements differ from the preview you saw. Review them again before saving.', 'preview_mismatch');
        }

        $started = hrtime(true);

        try {
            $result = $driver->applyObjectPlan($plan, $target, $this->options($profile));
        } catch (DatabaseDriverException $exception) {
            $this->cache->flush($user->id, $profile->id);
            $this->auditSave($user, $profile, $target, $plan, $head, new ObjectApplyResult(false, [], timeMs: round((hrtime(true) - $started) / 1e6, 3)));

            throw $exception;
        }

        if ($result->applied !== [] || $result->restored !== null) {
            $this->cache->flush($user->id, $profile->id);
        }

        $this->auditSave($user, $profile, $target, $plan, $head, $result);

        if (! $result->succeeded) {
            return ['result' => $result, 'object' => $target, 'definition' => null];
        }

        $target = $result->routineId !== null
            ? new ObjectReference($target->database, $target->schema, $target->kind, $target->name, null, $result->routineId)
            : $this->withLookupName($driver, $target);

        return ['result' => $result, 'object' => $target, 'definition' => $driver->readObjectDefinition($target)];
    }

    private function auditSave(User $user, ConnectionProfile $profile, ObjectReference $target, ObjectSavePlan $plan, CreateStatementHead $head, ObjectApplyResult $result): void
    {
        $this->audit->record('object.save', $user, [
            'connection_id' => $profile->id,
            'database' => $target->database,
            'schema' => $target->schema,
            'kind' => $target->kind->value,
            'name' => $target->name,
            'path' => $plan->path,
            'status' => $result->status(),
            'statement_sha256' => hash('sha256', $head->statement),
            'failed_index' => $result->failedIndex,
            'restored' => $result->restored,
            'duration_ms' => $result->timeMs,
        ]);
    }

    /**
     * Rename, drop, enable / disable a trigger, refresh a materialized view. A dry run
     * returns the plan and runs nothing.
     *
     * @throws DatabaseDriverException
     */
    public function action(User $user, ConnectionProfile $profile, ObjectReference $object, ObjectAction $action, ?string $newName, ?string $confirmName, bool $dryRun): SchemaChangePlan|SchemaApplyResult
    {
        [$driver, $object] = $this->open($user, $profile, $object);

        if (! $driver->objectExists($object)) {
            throw new DataRequestRejectedException(sprintf('“%s” was not found.', $object->name), 'object_not_found');
        }

        if ($action === ObjectAction::Rename) {
            if ($newName === null || $newName === '') {
                throw new SchemaChangeRejectedException('Enter the new name.', 'invalid_statement');
            }

            $this->assertAbsent($driver, $object->withName($newName));
        }

        if ($action === ObjectAction::Drop && ! $dryRun && $confirmName !== $object->name) {
            throw new SchemaChangeRejectedException('Type the name exactly as shown to confirm the drop.');
        }

        $plan = $driver->planObjectAction($object, $action, $newName);

        if ($dryRun) {
            return $plan;
        }

        $result = $driver->applySchemaPlan($plan, $this->options($profile));

        if ($result->applied !== []) {
            $this->cache->flush($user->id, $profile->id);
        }

        $this->audit->record('object.action', $user, [
            'connection_id' => $profile->id,
            'database' => $object->database,
            'schema' => $object->schema,
            'kind' => $object->kind->value,
            'name' => $object->name,
            'action' => $action->value,
            'status' => $result->status(),
            'statement_sha256' => hash('sha256', implode(";\n", $plan->statements)),
            'duration_ms' => $result->timeMs,
        ]);

        return $result;
    }

    /**
     * Analyze, optimize or vacuum a table. A dry run returns the plan and runs nothing.
     *
     * @return SchemaChangePlan|list<string> The plan, or the engine's messages.
     *
     * @throws DatabaseDriverException
     */
    public function maintenance(User $user, ConnectionProfile $profile, TableReference $table, MaintenanceAction $action, bool $dryRun): SchemaChangePlan|array
    {
        $this->metadata->ensureConnected($user, $profile);
        $table = new TableReference($table->name, $profile->type->supportsSchemas() ? $table->schema : null, $table->database);
        $driver = $this->editor($profile, (string) $table->database);

        if (! in_array($action->value, $driver->objectEditorInfo()['maintenance'], true)) {
            throw new SchemaChangeRejectedException(sprintf('%s is not available for this database engine.', ucfirst($action->value)), 'unsupported_change');
        }

        $plan = $driver->planMaintenance($table, $action);

        if ($dryRun) {
            return $plan;
        }

        $started = hrtime(true);
        $status = 'failed';

        try {
            $messages = $driver->runMaintenance($plan, $this->options($profile));
            $status = 'succeeded';

            return $messages;
        } finally {
            $this->audit->record('object.maintenance', $user, [
                'connection_id' => $profile->id,
                'database' => $table->database,
                'schema' => $table->schema,
                'table' => $table->name,
                'action' => $action->value,
                'status' => $status,
                'duration_ms' => round((hrtime(true) - $started) / 1e6, 3),
            ]);
        }
    }

    /**
     * Runs a procedure or function, as a ScriptRun the query results panel renders: one
     * outcome per result set, plus one holding the OUT / INOUT values.
     *
     * @param  list<?string>  $arguments
     *
     * @throws DatabaseDriverException
     */
    public function run(User $user, ConnectionProfile $profile, ObjectReference $routine, array $arguments): ScriptRun
    {
        [$driver, $routine] = $this->open($user, $profile, $routine);

        if (! $this->isRoutine($routine)) {
            throw new SchemaChangeRejectedException('Only procedures and functions can be run.', 'unsupported_change');
        }

        // As in the SQL editor: without a modify permission, statements run read-only.
        // Read-only unless the user may modify on this connection (a read share never may).
        $readOnly = ! $user->can(Permission::ModifyRecords->value, $profile) && ! $user->can(Permission::ModifySchema->value, $profile);
        $options = $this->connections->queryOptions(null, null, $readOnly, $this->configs->fromProfile($profile));
        $started = hrtime(true);

        try {
            $result = $driver->runRoutine($routine, $arguments, $options, $this->limits->maxResultSets, $options->maxRows);
            $call = $result->call;
            $outcomes = [];

            foreach ($result->resultSets as $set) {
                $outcomes[] = new StatementOutcome(count($outcomes), self::statement($call), StatementOutcome::SUCCEEDED, $set, executionTimeMs: $set->executionTimeMs);
            }

            if ($result->outValues !== []) {
                $outcomes[] = new StatementOutcome(count($outcomes), self::statement($call), StatementOutcome::SUCCEEDED, new QueryResult(
                    array_map(static fn (string $name): ResultColumn => new ResultColumn($name), array_map('strval', array_keys($result->outValues))),
                    [array_values($result->outValues)],
                    $result->executionTimeMs,
                ), executionTimeMs: $result->executionTimeMs);
            }

            if ($outcomes === []) {
                $outcomes[] = new StatementOutcome(0, self::statement($call), StatementOutcome::SUCCEEDED, new QueryResult([], [], $result->executionTimeMs, messages: ['The call completed.']), executionTimeMs: $result->executionTimeMs);
            }

            if ($result->resultSetsOmitted) {
                $last = $outcomes[count($outcomes) - 1];
                $outcomes[count($outcomes) - 1] = new StatementOutcome($last->index, $last->statement, $last->status, $last->result, executionTimeMs: $last->executionTimeMs, rowsOmitted: true);
            }
        } catch (QueryExecutionException $exception) {
            $call = $this->callText($routine);
            $outcomes = [new StatementOutcome(0, self::statement($call), StatementOutcome::FAILED, errorCode: $exception->errorCode(), errorMessage: $exception->getMessage(), executionTimeMs: round((hrtime(true) - $started) / 1e6, 3))];
        }

        $run = new ScriptRun((string) Str::uuid(), $routine->database, $outcomes, count($outcomes), round((hrtime(true) - $started) / 1e6, 3), false, false, $readOnly);

        $this->history->record($user, $profile, $call, $run);
        $this->audit->record('object.run', $user, [
            'connection_id' => $profile->id,
            'database' => $routine->database,
            'schema' => $routine->schema,
            'kind' => $routine->kind->value,
            'name' => $routine->name,
            'status' => $run->status(),
            'arguments' => count($arguments),
            'read_only' => $readOnly,
            'duration_ms' => (int) round($run->totalTimeMs),
        ]);

        return $run;
    }

    /**
     * @return array{plan: ObjectSavePlan, target: ObjectReference, head: CreateStatementHead}
     *
     * @throws DatabaseDriverException
     */
    private function plan(DatabaseDriverInterface&ObjectEditorInterface&SchemaEditorInterface $driver, ConnectionProfile $profile, ObjectReference $location, string $statement, ?string $baseVersion): array
    {
        $limit = (int) config('database-connections.schema.max_statement_bytes', 262144);

        if (strlen($statement) > $limit) {
            throw new SchemaChangeRejectedException(sprintf('The statement is longer than %d bytes.', $limit), 'invalid_statement');
        }

        $head = CreateStatementParser::for($profile->type)->parse($statement);

        if ($head->kind !== $location->kind) {
            throw new SchemaChangeRejectedException(sprintf('The statement creates a %s, but this is a %s.', str_replace('_', ' ', $head->kind->value), str_replace('_', ' ', $location->kind->value)), 'wrong_object');
        }

        $existing = $location->name === '' ? null : $location;
        $target = new ObjectReference(
            $location->database,
            $location->schema,
            $head->kind,
            $head->name,
            $head->kind === DatabaseObjectType::Trigger ? ($existing->table ?? $head->triggerTable) : null,
        );
        $current = null;

        if ($existing !== null) {
            $current = $this->current($driver, $existing);

            if ($baseVersion === null || ! hash_equals(self::version($current), $baseVersion)) {
                throw new SchemaChangeRejectedException('The object was changed since you opened it. Reload it and make your changes again.', 'schema_stale');
            }
        }

        if ($existing === null || ! $this->sameName($profile->type, $existing->name, $target->name)) {
            // A new overload (PostgreSQL, no OR REPLACE) is refused by the engine itself
            // when the signature exists; OR REPLACE would silently replace it.
            $overload = $profile->type === DatabaseType::PostgreSQL && $this->isRoutine($target) && ! $head->orReplace;

            if (! $overload) {
                $this->assertAbsent($driver, $target);
            }
        }

        return ['plan' => $driver->planObjectSave($existing, $current, $target, $head), 'target' => $target, 'head' => $head];
    }

    private function sameName(DatabaseType $type, string $a, string $b): bool
    {
        return $type === DatabaseType::PostgreSQL ? $a === $b : mb_strtolower($a) === mb_strtolower($b);
    }

    /**
     * @throws DatabaseDriverException
     */
    private function current(ObjectEditorInterface $driver, ObjectReference $object): string
    {
        return $driver->readObjectDefinition($object)
            ?? throw new DataRequestRejectedException(sprintf('“%s” was not found.', $object->name), 'object_not_found');
    }

    /**
     * @throws DatabaseDriverException
     */
    private function assertAbsent(ObjectEditorInterface $driver, ObjectReference $object): void
    {
        if ($driver->objectExists(new ObjectReference($object->database, $object->schema, $object->kind, $object->name))) {
            throw new SchemaChangeRejectedException(sprintf('A %s named “%s” already exists.', str_replace('_', ' ', $object->kind->value), $object->name), 'object_exists');
        }
    }

    /**
     * A routine's lookup name after a save when the driver did not report one, if
     * exactly one routine carries its name.
     */
    private function withLookupName(DatabaseDriverInterface $driver, ObjectReference $object): ObjectReference
    {
        if (! $this->isRoutine($object)) {
            return $object;
        }

        try {
            $matches = array_values(array_filter(
                $driver->getRoutines($object->database, $object->schema),
                static fn (RoutineInfo $routine): bool => $routine->name === $object->name && $routine->kind === $object->kind,
            ));
        } catch (Throwable) {
            return $object;
        }

        return count($matches) === 1
            ? new ObjectReference($object->database, $object->schema, $object->kind, $object->name, null, $matches[0]->specificName)
            : $object;
    }

    private function isRoutine(ObjectReference $object): bool
    {
        return $object->kind === DatabaseObjectType::Procedure || $object->kind === DatabaseObjectType::Function;
    }

    private static function version(string $definition): string
    {
        return hash('sha256', $definition);
    }

    private static function statement(string $sql): SqlStatement
    {
        return new SqlStatement($sql, 1, 1, 1, mb_strlen($sql) + 1);
    }

    /**
     * The call as history shows it when the driver failed before returning one.
     */
    private function callText(ObjectReference $routine): string
    {
        return sprintf('%s %s(…)', $routine->kind === DatabaseObjectType::Function ? 'SELECT' : 'CALL', $routine->name);
    }

    private function options(ConnectionProfile $profile): QueryOptions
    {
        return $this->connections->queryOptions(null, null, false, $this->configs->fromProfile($profile));
    }

    /**
     * @return array{DatabaseDriverInterface&ObjectEditorInterface&SchemaEditorInterface, ObjectReference}
     *
     * @throws DatabaseDriverException
     */
    private function open(User $user, ConnectionProfile $profile, ObjectReference $object): array
    {
        // Before anything is read or opened: the profile must be connected for this user.
        $this->metadata->ensureConnected($user, $profile);

        $object = new ObjectReference(
            $object->database,
            $profile->type->supportsSchemas() ? $object->schema : null,
            $object->kind,
            $object->name,
            $object->table,
            $object->lookupName,
        );
        $driver = $this->editor($profile, $object->database);

        if (! in_array($object->kind->value, $driver->objectEditorInfo()['kinds'], true)) {
            throw new SchemaChangeRejectedException(sprintf('This database engine has no %ss.', str_replace('_', ' ', $object->kind->value)), 'unsupported_change');
        }

        return [$driver, $object];
    }

    /**
     * @throws DatabaseDriverException
     */
    private function editor(ConnectionProfile $profile, string $database): DatabaseDriverInterface&ObjectEditorInterface&SchemaEditorInterface
    {
        // As for the table designer: engines that bind a connection to one database
        // (PostgreSQL) get a connection per database; the others name the database.
        $driver = $this->connections->connection(
            $this->configs->fromProfile($profile),
            $profile->type->databaseBoundConnections() ? $database : null,
        );

        if (! $driver instanceof ObjectEditorInterface || ! $driver instanceof SchemaEditorInterface || ! $driver->capabilities()->supports(DriverFeature::ObjectEditing)) {
            throw new SchemaChangeRejectedException('The object editor is not available for this database engine yet.', 'unsupported_change');
        }

        return $driver;
    }
}
