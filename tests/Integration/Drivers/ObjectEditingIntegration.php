<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\ObjectEditorInterface;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Query\QueryOptions;
use App\Enums\DatabaseObjectType;
use App\Enums\DriverFeature;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Support\Sql\CreateStatementParser;

/**
 * Object editor (Phase 6B) tests shared by the MariaDB, PostgreSQL and SQLite driver
 * tests. Objects are created in the fixture database, which tearDown drops.
 */
trait ObjectEditingIntegration
{
    /**
     * Creates one object of every kind the engine edits.
     *
     * @return list<ObjectReference>
     */
    abstract protected function objectFixtures(): array;

    /** Whether an object save runs in one transaction (CockroachDB: yes, table DDL: no). */
    protected function objectDdlIsTransactional(): bool
    {
        return $this->transactionalDdl();
    }

    protected function objectEditor(): ObjectEditorInterface
    {
        $this->assertTrue($this->driver->capabilities()->supports(DriverFeature::ObjectEditing));
        $this->assertInstanceOf(ObjectEditorInterface::class, $this->driver);

        return $this->driver;
    }

    protected function objectRef(DatabaseObjectType $kind, string $name, ?string $table = null, ?string $lookupName = null): ObjectReference
    {
        return new ObjectReference($this->fixtureDatabase(), $this->fixtureSchema(), $kind, $name, $table, $lookupName);
    }

    /**
     * The name as a statement writes it (PostgreSQL statements must be schema-qualified).
     */
    protected function objectName(string $name): string
    {
        return $this->fixtureSchema() !== null ? $this->fixtureSchema().'.'.$name : $name;
    }

    protected function saveObject(?ObjectReference $existing, string $sql): ObjectApplyResult
    {
        return $this->objectEditor()->applyObjectPlan(...$this->planObject($existing, $sql));
    }

    /**
     * @return array{ObjectSavePlan, ObjectReference, QueryOptions}
     */
    protected function planObject(?ObjectReference $existing, string $sql): array
    {
        $editor = $this->objectEditor();
        $head = CreateStatementParser::for($this->driver->type())->parse($sql);
        $target = new ObjectReference($this->fixtureDatabase(), $this->fixtureSchema(), $head->kind, $head->name, $head->triggerTable);
        $current = $existing !== null ? $editor->readObjectDefinition($existing) : null;

        return [$editor->planObjectSave($existing, $current, $target, $head), $target, new QueryOptions(timeoutSeconds: 30)];
    }

    public function test_unchanged_definitions_round_trip(): void
    {
        $editor = $this->objectEditor();

        foreach ($this->objectFixtures() as $object) {
            $before = $editor->readObjectDefinition($object);
            $this->assertNotNull($before, $object->kind->value.' '.$object->name);

            $result = $this->saveObject($object, $before);
            $this->assertTrue($result->succeeded, $object->kind->value.': '.$result->message);

            $this->assertSame($before, $editor->readObjectDefinition($object), $object->kind->value.' '.$object->name);
        }
    }

    public function test_create_edit_rename_drop_view(): void
    {
        $editor = $this->objectEditor();
        $view = $this->objectRef(DatabaseObjectType::View, 'dbs_names');

        $created = $this->saveObject(null, 'CREATE VIEW '.$this->objectName('dbs_names').' AS SELECT name FROM dbs_customers WHERE id = 1');
        $this->assertTrue($created->succeeded, (string) $created->message);
        $this->assertSame(['Ada'], array_column($this->driver->executeQuery('SELECT name FROM dbs_names')->rows, 0));

        $edited = $this->saveObject($view, 'CREATE VIEW '.$this->objectName('dbs_names').' AS SELECT name FROM dbs_customers WHERE id = 2');
        $this->assertTrue($edited->succeeded, (string) $edited->message);
        $this->assertSame(['Grace'], array_column($this->driver->executeQuery('SELECT name FROM dbs_names')->rows, 0));

        if (in_array('view', $editor->objectEditorInfo()['rename'], true)) {
            $renamed = $this->schemaEditor()->applySchemaPlan($editor->planObjectAction($view, ObjectAction::Rename, 'dbs_names2'), new QueryOptions(timeoutSeconds: 30));
            $this->assertTrue($renamed->succeeded, (string) $renamed->message);
            $this->assertNull($editor->readObjectDefinition($view));
            $view = $view->withName('dbs_names2');
        }

        $this->assertNotNull($editor->readObjectDefinition($view));
        $dropped = $this->schemaEditor()->applySchemaPlan($editor->planObjectAction($view, ObjectAction::Drop, null), new QueryOptions(timeoutSeconds: 30));
        $this->assertTrue($dropped->succeeded, (string) $dropped->message);
        $this->assertNull($editor->readObjectDefinition($view));
    }

    public function test_wrong_kind_is_rolled_back(): void
    {
        if (! $this->objectDdlIsTransactional()) {
            $this->markTestSkipped('Object DDL is not transactional on this engine.');
        }

        $view = $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers');
        $before = $this->objectEditor()->readObjectDefinition($view);

        // The statements run, but what they leave is not the target: the transaction is rolled back.
        $plan = new ObjectSavePlan([
            'DROP VIEW '.$this->objectName('dbs_big_customers'),
            'CREATE VIEW '.$this->objectName('dbs_other').' AS SELECT 1 AS one',
        ], [], true, 'drop_create');
        $result = $this->objectEditor()->applyObjectPlan($plan, $view, new QueryOptions(timeoutSeconds: 30));

        $this->assertFalse($result->succeeded);
        $this->assertSame('wrong_object', $result->errorCode);
        $this->assertSame([], $result->applied);
        $this->assertSame($before, $this->objectEditor()->readObjectDefinition($view));
        $this->assertNull($this->objectEditor()->readObjectDefinition($this->objectRef(DatabaseObjectType::View, 'dbs_other')));
    }

    public function test_maintenance_returns_messages(): void
    {
        $editor = $this->objectEditor();

        foreach ($editor->objectEditorInfo()['maintenance'] as $action) {
            $messages = $editor->runMaintenance(
                $editor->planMaintenance($this->table('dbs_customers'), MaintenanceAction::from($action)),
                new QueryOptions(timeoutSeconds: 60),
            );

            $this->assertNotEmpty($messages, $action);
        }
    }
}
