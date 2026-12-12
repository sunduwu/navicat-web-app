<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Services\Database\Objects\ObjectPlanner;
use App\Support\Sql\CreateStatementHead;

/**
 * SQLite: views and triggers only, no ALTER for either; DDL is transactional, so an
 * edit is DROP + CREATE in one transaction.
 */
final class SqliteObjectPlanner extends ObjectPlanner
{
    public function planSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head, ?string $existingIdentityArgs = null): ObjectSavePlan
    {
        $this->assertKind($target);
        $this->assertTarget($existing, $target, $head);

        $plan = $this->createPlan($existing, $target, $head, true);

        if ($plan !== null || $existing === null) {
            return $plan ?? new ObjectSavePlan([$head->statement], [], true, 'create');
        }

        return new ObjectSavePlan([$this->drop($existing), $head->statement], [], true, 'drop_create');
    }

    public function planAction(ObjectReference $object, ObjectAction $action, ?string $newName, ?string $identityArgs = null): SchemaChangePlan
    {
        $this->assertKind($object);

        return match ($action) {
            ObjectAction::Drop => new SchemaChangePlan([$this->drop($object)], [self::dropWarning($object)], true),
            ObjectAction::Rename => throw self::unsupported('SQLite cannot rename views or triggers; save under the new name and drop the old one.'),
            ObjectAction::Enable, ObjectAction::Disable => throw self::unsupported('SQLite triggers cannot be enabled or disabled.'),
            ObjectAction::Refresh => throw self::unsupported('SQLite has no materialized views.'),
        };
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        $database = ($this->quote)($table->database ?? 'main');

        return match ($action) {
            MaintenanceAction::Analyze => new SchemaChangePlan(['ANALYZE '.$database.'.'.($this->quote)($table->name)], [], false),
            MaintenanceAction::Vacuum => new SchemaChangePlan(['VACUUM '.$database], [
                new SchemaWarning('whole_database', 'SQLite vacuums the whole database file, not one table.', false),
            ], false),
            MaintenanceAction::Optimize => throw self::unsupported('SQLite has no OPTIMIZE; use Vacuum.'),
        };
    }

    protected function locationQualifier(ObjectReference $object): string
    {
        return $object->database;
    }

    private function assertKind(ObjectReference $object): void
    {
        if ($object->kind !== DatabaseObjectType::View && $object->kind !== DatabaseObjectType::Trigger) {
            throw self::unsupported('SQLite only has views and triggers.');
        }
    }

    private function drop(ObjectReference $object): string
    {
        return sprintf('DROP %s %s.%s', strtoupper($object->kind->value), ($this->quote)($object->database), ($this->quote)($object->name));
    }
}
