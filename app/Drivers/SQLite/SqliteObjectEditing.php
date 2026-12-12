<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\DatabaseObjectType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Support\Sql\CreateStatementHead;

/**
 * The object editor for SQLite (ObjectEditorInterface), used by SqliteDriver: views and
 * triggers, whose definition is the CREATE statement SQLite stored.
 */
trait SqliteObjectEditing
{
    public function readObjectDefinition(ObjectReference $object): ?string
    {
        $rows = $this->objectRows($object);

        return $rows === [] ? null : (string) $rows[0]['sql'];
    }

    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        $plan = $this->objectPlanner()->planSave($existing, $currentDefinition, $target, $head);

        if ($existing === null || $existing->kind !== DatabaseObjectType::View || $plan->path !== 'drop_create') {
            return $plan;
        }

        // DROP VIEW drops the view's INSTEAD OF triggers with it: create them again.
        $master = $this->qualifiedMaster($existing->database !== '' ? $existing->database : 'main');
        $triggers = $this->select("SELECT sql FROM {$master} WHERE type = 'trigger' AND tbl_name = ? COLLATE NOCASE ORDER BY rowid", [$existing->name]);

        return $plan->followedBy(array_map(static fn (array $row): string => (string) $row['sql'], $triggers));
    }

    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan
    {
        return $this->objectPlanner()->planAction($object, $action, $newName);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        return $this->objectPlanner()->planMaintenance(new TableReference($table->name, null, $this->databaseOf($table)), $action);
    }

    public function objectEditorInfo(): array
    {
        return [
            'kinds' => ['view', 'trigger'],
            'rename' => [],
            'triggerToggle' => false,
            'maintenance' => ['analyze', 'vacuum'],
            'definerClause' => false,
        ];
    }

    public function objectExists(ObjectReference $object): bool
    {
        return $this->objectRows($object) !== [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function objectRows(ObjectReference $object): array
    {
        if ($object->kind !== DatabaseObjectType::View && $object->kind !== DatabaseObjectType::Trigger) {
            return [];
        }

        $master = $this->qualifiedMaster($object->database !== '' ? $object->database : 'main');

        return $this->select(
            "SELECT sql FROM {$master} WHERE type = ? AND name = ? COLLATE NOCASE"
            .($object->table !== null ? ' AND tbl_name = ? COLLATE NOCASE' : ''),
            [$object->kind->value, $object->name, ...($object->table !== null ? [$object->table] : [])],
        );
    }

    private function objectPlanner(): SqliteObjectPlanner
    {
        return new SqliteObjectPlanner(fn (string $identifier): string => $this->quoteIdentifier($identifier));
    }
}
