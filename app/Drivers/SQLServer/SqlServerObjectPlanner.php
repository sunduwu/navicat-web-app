<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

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
use Closure;

/**
 * SQL Server: DDL is transactional, so every save is one transaction. An edited object is
 * changed in place: a plain CREATE runs as ALTER (SQL Server stores it as CREATE again,
 * so the text reads back as written), CREATE OR ALTER runs as written. Permissions and
 * the objects that use it are kept.
 *
 * Renaming views and routines is not offered: sp_rename leaves their stored text with
 * the old name.
 */
final class SqlServerObjectPlanner extends ObjectPlanner
{
    /**
     * @param  Closure(string): string  $quote
     * @param  string  $defaultSchema  SCHEMA_NAME() of the connection: where an unqualified name goes.
     */
    public function __construct(Closure $quote, private readonly string $defaultSchema)
    {
        parent::__construct($quote);
    }

    /**
     * @param  bool  $triggerDisabled  The edited trigger is disabled: it stays so.
     */
    public function planSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head, ?string $existingIdentityArgs = null, bool $triggerDisabled = false): ObjectSavePlan
    {
        $this->assertTarget($existing, $target, $head);
        $schema = ($existing ?? $target)->schema ?? $this->defaultSchema;

        if ($head->qualifier === null && ! $this->sameName($schema, $this->defaultSchema)) {
            throw new SchemaChangeRejectedException(sprintf('Write the name with its schema (%s.%s): an unqualified name goes to %s.', $schema, $head->name, $this->defaultSchema), 'invalid_statement');
        }

        $plan = $this->createPlan($existing, $target, $head, true);

        if ($plan !== null || $existing === null) {
            return $plan ?? new ObjectSavePlan([$head->statement], [], true, 'create');
        }

        $statement = $head->orReplace ? $head->statement : $this->asAlter($head->statement);
        $plan = new ObjectSavePlan([$statement], [
            new SchemaWarning('replace_in_place', 'Altered in place: its permissions are kept and objects that use it keep working. If SQL Server refuses the change, nothing is changed.', false),
        ], true, 'replace');

        if ($existing->kind === DatabaseObjectType::Trigger && $triggerDisabled) {
            return $plan->followedBy([$this->triggerToggle($existing, 'DISABLE')]);
        }

        return $plan;
    }

    public function planAction(ObjectReference $object, ObjectAction $action, ?string $newName, ?string $identityArgs = null): SchemaChangePlan
    {
        $statement = match ($action) {
            ObjectAction::Drop => match ($object->kind) {
                DatabaseObjectType::View, DatabaseObjectType::Procedure, DatabaseObjectType::Function, DatabaseObjectType::Trigger => sprintf('DROP %s %s', strtoupper($object->kind->value), $this->qualified($object->schema, $object->name)),
                default => throw self::unsupported('This kind of object cannot be edited here.'),
            },
            ObjectAction::Rename => throw self::unsupported('SQL Server views, routines and triggers are not renamed here: sp_rename would leave their definition with the old name. Save a copy under the new name and drop the old one.'),
            ObjectAction::Enable, ObjectAction::Disable => $object->kind === DatabaseObjectType::Trigger
                ? $this->triggerToggle($object, strtoupper($action->value))
                : throw self::unsupported('Only triggers can be enabled or disabled.'),
            ObjectAction::Refresh => throw self::unsupported('SQL Server has no materialized views to refresh.'),
        };

        return new SchemaChangePlan([$statement], $action === ObjectAction::Drop ? [self::dropWarning($object)] : [], true);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        $qualified = $this->qualified($table->schema, $table->name);

        return match ($action) {
            MaintenanceAction::Analyze => new SchemaChangePlan(['UPDATE STATISTICS '.$qualified], [], false),
            MaintenanceAction::Optimize => new SchemaChangePlan(['ALTER INDEX ALL ON '.$qualified.' REBUILD'], [
                new SchemaWarning('rebuild_locks', 'Rebuilding the indexes locks the table until it is done (online rebuilds need the Enterprise edition).', false),
            ], false),
            MaintenanceAction::Vacuum => throw self::unsupported('SQL Server has no VACUUM; use Optimize to rebuild the indexes.'),
        };
    }

    protected function locationQualifier(ObjectReference $object): string
    {
        return $object->schema ?? $this->defaultSchema;
    }

    /**
     * The statement with its leading CREATE written as ALTER (comments before it kept).
     *
     * @throws SchemaChangeRejectedException
     */
    private function asAlter(string $statement): string
    {
        if (preg_match('/^((?:\s+|--[^\n]*(?:\n|$)|\/\*.*?\*\/)*)CREATE\b/is', $statement, $match) !== 1) {
            throw new SchemaChangeRejectedException('The statement must start with CREATE.', 'invalid_statement');
        }

        return $match[1].'ALTER'.substr($statement, strlen($match[0]));
    }

    private function triggerToggle(ObjectReference $trigger, string $toggle): string
    {
        return sprintf('%s TRIGGER %s ON %s', $toggle, $this->qualified($trigger->schema, $trigger->name), $this->qualified($trigger->schema, (string) $trigger->table));
    }

    private function qualified(?string $schema, string $name): string
    {
        return ($this->quote)($schema ?? $this->defaultSchema).'.'.($this->quote)($name);
    }
}
