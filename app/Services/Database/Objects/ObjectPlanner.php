<?php

declare(strict_types=1);

namespace App\Services\Database\Objects;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;
use Closure;

/**
 * Turns an object's new CREATE statement, or an action on it, into the statements one
 * engine runs. Pure: no connection, so every path is unit-tested.
 */
abstract class ObjectPlanner
{
    /**
     * @param  Closure(string): string  $quote  The driver's identifier quoting.
     */
    public function __construct(protected readonly Closure $quote) {}

    /**
     * @param  ?ObjectReference  $existing  The object being edited (null: a new one).
     * @param  ObjectReference  $target  What the statement creates (its name read from the head).
     * @param  ?string  $existingIdentityArgs  PostgreSQL routines: the edited overload's identity arguments.
     *
     * @throws SchemaChangeRejectedException
     */
    abstract public function planSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head, ?string $existingIdentityArgs = null): ObjectSavePlan;

    /**
     * @throws SchemaChangeRejectedException
     */
    abstract public function planAction(ObjectReference $object, ObjectAction $action, ?string $newName, ?string $identityArgs = null): SchemaChangePlan;

    /**
     * @throws SchemaChangeRejectedException
     */
    abstract public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan;

    /**
     * The schema (PostgreSQL) or database (MySQL, SQLite) a written qualifier must name.
     */
    abstract protected function locationQualifier(ObjectReference $object): ?string;

    /**
     * Whether two names denote the same object (PostgreSQL: exact; others: case-insensitive).
     */
    protected function sameName(string $a, string $b): bool
    {
        return mb_strtolower($a) === mb_strtolower($b);
    }

    /**
     * The statement must create an object of the edited kind, in the edited schema or
     * database, and a trigger must be on the edited table.
     *
     * @throws SchemaChangeRejectedException wrong_object
     */
    protected function assertTarget(?ObjectReference $existing, ObjectReference $target, CreateStatementHead $head): void
    {
        $expected = $existing ?? $target;

        if ($head->kind !== $expected->kind || $target->kind !== $expected->kind) {
            throw new SchemaChangeRejectedException(sprintf('The statement creates a %s, but this is a %s.', self::label($head->kind), self::label($expected->kind)), 'wrong_object');
        }

        $location = $this->locationQualifier($expected);

        if ($head->qualifier !== null && ($location === null || ! $this->sameName($head->qualifier, $location))) {
            throw new SchemaChangeRejectedException(sprintf('The statement creates the object in “%s”; it can only be saved in “%s”.', $head->qualifier, (string) $location), 'wrong_object');
        }

        if (! $this->sameName($head->name, $target->name)) {
            throw new SchemaChangeRejectedException('The statement does not create the object being saved.', 'wrong_object');
        }

        if ($expected->kind === DatabaseObjectType::Trigger) {
            $table = $expected->table;

            if ($head->triggerTable === null || $table === null || ! $this->sameName($head->triggerTable, $table)
                || ($head->triggerTableQualifier !== null && ($location === null || ! $this->sameName($head->triggerTableQualifier, $location)))) {
                throw new SchemaChangeRejectedException(sprintf('The trigger must stay on “%s”.', (string) $table), 'wrong_object');
            }
        }
    }

    /**
     * A new object, or a copy under a new name: the statement alone.
     */
    protected function createPlan(?ObjectReference $existing, ObjectReference $target, CreateStatementHead $head, bool $atomic): ?ObjectSavePlan
    {
        if ($existing === null) {
            return new ObjectSavePlan([$head->statement], [], $atomic, 'create');
        }

        if (! $this->sameName($existing->name, $target->name)) {
            return new ObjectSavePlan([$head->statement], [
                new SchemaWarning('creates_copy', sprintf('The name changed: “%s” is created and “%s” is kept.', $target->name, $existing->name), false),
            ], $atomic, 'copy');
        }

        return null;
    }

    protected static function label(DatabaseObjectType $kind): string
    {
        return match ($kind) {
            DatabaseObjectType::MaterializedView => 'materialized view',
            default => $kind->value,
        };
    }

    protected static function dropWarning(ObjectReference $object): SchemaWarning
    {
        return new SchemaWarning('drop_object', sprintf('The %s “%s” will be dropped.', self::label($object->kind), $object->name), true);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    protected static function newName(?string $newName, ObjectReference $object): string
    {
        $name = trim((string) $newName);

        if ($name === '' || mb_strlen($name) > 128) {
            throw new SchemaChangeRejectedException('Enter a new name (at most 128 characters).', 'invalid_statement');
        }

        if ($name === $object->name) {
            throw new SchemaChangeRejectedException('The new name is the current name.', 'invalid_statement');
        }

        return $name;
    }

    protected static function unsupported(string $message): SchemaChangeRejectedException
    {
        return new SchemaChangeRejectedException($message, 'unsupported_change');
    }
}
