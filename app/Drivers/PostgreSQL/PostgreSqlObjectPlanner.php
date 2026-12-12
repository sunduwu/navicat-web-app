<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Objects\ObjectPlanner;
use App\Support\Sql\CreateStatementHead;

/**
 * PostgreSQL: DDL is transactional, so every save is one transaction. A statement that
 * says CREATE OR REPLACE replaces the object in place (objects that use it keep working);
 * otherwise the old object is dropped first.
 */
final class PostgreSqlObjectPlanner extends ObjectPlanner
{
    public function planSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head, ?string $existingIdentityArgs = null, ?string $existingOid = null): ObjectSavePlan
    {
        if ($head->kind === DatabaseObjectType::Trigger ? $head->triggerTableQualifier === null : $head->qualifier === null) {
            throw new SchemaChangeRejectedException(
                $head->kind === DatabaseObjectType::Trigger ? 'Write the trigger\'s table with its schema (ON schema.table).' : 'Write the name with its schema (schema.name), so the search path does not decide where it goes.',
                'invalid_statement',
            );
        }

        $this->assertTarget($existing, $target, $head);

        $plan = $this->createPlan($existing, $target, $head, true);

        if ($plan !== null || $existing === null) {
            return $plan ?? new ObjectSavePlan([$head->statement], [], true, 'create');
        }

        if ($head->kind === DatabaseObjectType::MaterializedView) {
            return new ObjectSavePlan([$this->drop($existing, $existingIdentityArgs), $head->statement], [
                new SchemaWarning('data_recomputed', 'The materialized view is dropped and created again: its data is recomputed, and its indexes, grants and comment are dropped with it.', false),
            ], true, 'drop_create');
        }

        if ($head->orReplace) {
            $routine = $existing->kind === DatabaseObjectType::Function || $existing->kind === DatabaseObjectType::Procedure;

            return new ObjectSavePlan([$head->statement], [
                new SchemaWarning('replace_in_place', 'Replaced in place (CREATE OR REPLACE): objects that use it keep working. If PostgreSQL refuses the change, nothing is changed.', false),
            ], true, 'replace', dropOldOverload: $routine && $existingIdentityArgs !== null ? $this->drop($existing, $existingIdentityArgs) : null, replacedRoutine: $routine ? $existingOid : null);
        }

        return new ObjectSavePlan([$this->drop($existing, $existingIdentityArgs), $head->statement], $existing->kind === DatabaseObjectType::Trigger ? [] : [
            new SchemaWarning('grants_dropped', 'Dropped and created again: its grants and comment are dropped with it. Write CREATE OR REPLACE to keep them.', false),
        ], true, 'drop_create');
    }

    /**
     * A trigger that is created again (or replaced) fires normally, whatever its state
     * was: a disabled one must not start firing because its definition was edited.
     *
     * @param  string  $state  pg_trigger.tgenabled of the trigger before the save.
     */
    public function keepTriggerState(ObjectSavePlan $plan, ObjectReference $trigger, string $state): ObjectSavePlan
    {
        $clause = ['D' => 'DISABLE', 'R' => 'ENABLE REPLICA', 'A' => 'ENABLE ALWAYS'][$state] ?? null;

        if ($clause === null || ! in_array($plan->path, ['replace', 'drop_create'], true)) {
            return $plan;
        }

        return $plan->followedBy([
            sprintf('ALTER TABLE %s %s TRIGGER %s', $this->qualified($trigger, (string) $trigger->table), $clause, ($this->quote)($trigger->name)),
        ]);
    }

    public function planAction(ObjectReference $object, ObjectAction $action, ?string $newName, ?string $identityArgs = null): SchemaChangePlan
    {
        $statement = match ($action) {
            ObjectAction::Drop => $this->drop($object, $identityArgs),
            ObjectAction::Rename => $this->rename($object, self::newName($newName, $object), $identityArgs),
            ObjectAction::Enable, ObjectAction::Disable => $object->kind === DatabaseObjectType::Trigger
                ? sprintf('ALTER TABLE %s %s TRIGGER %s', $this->qualified($object, (string) $object->table), strtoupper($action->value), ($this->quote)($object->name))
                : throw self::unsupported('Only triggers can be enabled or disabled.'),
            ObjectAction::Refresh => $object->kind === DatabaseObjectType::MaterializedView
                ? 'REFRESH MATERIALIZED VIEW '.$this->qualified($object, $object->name)
                : throw self::unsupported('Only materialized views can be refreshed.'),
        };

        return new SchemaChangePlan([$statement], $action === ObjectAction::Drop ? [self::dropWarning($object)] : [], true);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        $qualified = ($table->schema !== null ? ($this->quote)($table->schema).'.' : '').($this->quote)($table->name);

        return match ($action) {
            MaintenanceAction::Analyze => new SchemaChangePlan(['ANALYZE '.$qualified], [], true),
            MaintenanceAction::Vacuum => new SchemaChangePlan(['VACUUM '.$qualified], [], false),
            MaintenanceAction::Optimize => throw self::unsupported('PostgreSQL has no OPTIMIZE; use Vacuum.'),
        };
    }

    protected function locationQualifier(ObjectReference $object): ?string
    {
        return $object->schema;
    }

    protected function sameName(string $a, string $b): bool
    {
        return $a === $b;
    }

    private function qualified(ObjectReference $object, string $name): string
    {
        return ($object->schema !== null ? ($this->quote)($object->schema).'.' : '').($this->quote)($name);
    }

    private function drop(ObjectReference $object, ?string $identityArgs): string
    {
        return match ($object->kind) {
            DatabaseObjectType::View => 'DROP VIEW '.$this->qualified($object, $object->name),
            DatabaseObjectType::MaterializedView => 'DROP MATERIALIZED VIEW '.$this->qualified($object, $object->name),
            DatabaseObjectType::Function, DatabaseObjectType::Procedure => sprintf('DROP %s %s(%s)', strtoupper($object->kind->value), $this->qualified($object, $object->name), (string) $identityArgs),
            DatabaseObjectType::Trigger => sprintf('DROP TRIGGER %s ON %s', ($this->quote)($object->name), $this->qualified($object, (string) $object->table)),
            default => throw self::unsupported('This kind of object cannot be edited here.'),
        };
    }

    private function rename(ObjectReference $object, string $newName, ?string $identityArgs): string
    {
        $to = ($this->quote)($newName);

        return match ($object->kind) {
            DatabaseObjectType::View => sprintf('ALTER VIEW %s RENAME TO %s', $this->qualified($object, $object->name), $to),
            DatabaseObjectType::MaterializedView => sprintf('ALTER MATERIALIZED VIEW %s RENAME TO %s', $this->qualified($object, $object->name), $to),
            DatabaseObjectType::Function, DatabaseObjectType::Procedure => sprintf('ALTER %s %s(%s) RENAME TO %s', strtoupper($object->kind->value), $this->qualified($object, $object->name), (string) $identityArgs, $to),
            DatabaseObjectType::Trigger => sprintf('ALTER TRIGGER %s ON %s RENAME TO %s', ($this->quote)($object->name), $this->qualified($object, (string) $object->table), $to),
            default => throw self::unsupported('This kind of object cannot be renamed here.'),
        };
    }
}
