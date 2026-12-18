<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Objects;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Drivers\SQLServer\SqlServerObjectPlanner;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementParser;
use PHPUnit\Framework\TestCase;

final class SqlServerObjectPlannerTest extends TestCase
{
    private function planner(string $defaultSchema = 'dbo'): SqlServerObjectPlanner
    {
        return new SqlServerObjectPlanner(static fn (string $identifier): string => '['.str_replace(']', ']]', $identifier).']', $defaultSchema);
    }

    private static function ref(DatabaseObjectType $kind, string $name, ?string $table = null, string $schema = 'dbo'): ObjectReference
    {
        return new ObjectReference('shop', $schema, $kind, $name, $table);
    }

    private function save(?ObjectReference $existing, string $sql, string $schema = 'dbo', bool $disabled = false): ObjectSavePlan
    {
        $head = CreateStatementParser::for(DatabaseType::SQLServer)->parse($sql);
        $target = new ObjectReference('shop', $schema, $head->kind, $head->name, $head->triggerTable);

        return $this->planner()->planSave($existing, $existing === null ? null : 'old definition', $target, $head, triggerDisabled: $disabled);
    }

    private function assertRefused(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$code}.");
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame($code, $exception->errorCode(), $exception->getMessage());
        }
    }

    public function test_a_new_object_runs_as_written(): void
    {
        $plan = $this->save(null, 'CREATE PROCEDURE dbo.p @a int AS SELECT @a');

        $this->assertSame(['CREATE PROCEDURE dbo.p @a int AS SELECT @a'], $plan->statements);
        $this->assertSame('create', $plan->path);
        $this->assertTrue($plan->atomic);
    }

    public function test_an_edited_object_is_altered_in_place(): void
    {
        $plan = $this->save(self::ref(DatabaseObjectType::View, 'v'), "-- note\n/* x */ create VIEW [dbo].[v] AS SELECT 2 AS a");

        // Comments before CREATE are not part of the statement (the splitter leaves them out).
        $this->assertSame(['ALTER VIEW [dbo].[v] AS SELECT 2 AS a'], $plan->statements, 'SQL Server stores ALTER as CREATE: the text reads back unchanged.');
        $this->assertSame(["ALTER /* keep */ PROCEDURE dbo.p AS SELECT 'CREATE'"], $this->save(self::ref(DatabaseObjectType::Procedure, 'p'), "CREATE /* keep */ PROCEDURE dbo.p AS SELECT 'CREATE'")->statements);
        $this->assertSame('replace', $plan->path);
        $this->assertSame(['replace_in_place'], array_map(static fn ($w): string => $w->code, $plan->warnings));

        $orAlter = $this->save(self::ref(DatabaseObjectType::Function, 'f'), 'CREATE OR ALTER FUNCTION dbo.f() RETURNS int AS BEGIN RETURN 1 END');
        $this->assertSame(['CREATE OR ALTER FUNCTION dbo.f() RETURNS int AS BEGIN RETURN 1 END'], $orAlter->statements);
    }

    public function test_a_disabled_trigger_stays_disabled(): void
    {
        $trigger = self::ref(DatabaseObjectType::Trigger, 'tr', 't');
        $plan = $this->save($trigger, 'CREATE TRIGGER dbo.tr ON dbo.t AFTER INSERT AS SET NOCOUNT ON', disabled: true);

        $this->assertSame(['ALTER TRIGGER dbo.tr ON dbo.t AFTER INSERT AS SET NOCOUNT ON', 'DISABLE TRIGGER [dbo].[tr] ON [dbo].[t]'], $plan->statements);
    }

    public function test_the_name_must_stay_in_the_schema(): void
    {
        $this->assertRefused('wrong_object', fn () => $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW sales.v AS SELECT 1'));
        // Unqualified names go to the login's default schema: only right when that is the object's.
        $this->assertRefused('invalid_statement', fn () => $this->save(self::ref(DatabaseObjectType::View, 'v', schema: 'sales'), 'CREATE VIEW v AS SELECT 1', 'sales'));
        $this->assertSame(['ALTER VIEW v AS SELECT 1'], $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW v AS SELECT 1')->statements);
        $this->assertRefused('wrong_object', fn () => $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE PROCEDURE dbo.v AS SELECT 1'));
    }

    public function test_actions_and_maintenance(): void
    {
        $planner = $this->planner();
        $trigger = self::ref(DatabaseObjectType::Trigger, 'tr]x', 't');

        $this->assertSame(['DROP VIEW [dbo].[v]'], $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Drop, null)->statements);
        $this->assertSame(['DROP PROCEDURE [dbo].[p]'], $planner->planAction(self::ref(DatabaseObjectType::Procedure, 'p'), ObjectAction::Drop, null)->statements);
        $this->assertSame(['DROP FUNCTION [dbo].[f]'], $planner->planAction(self::ref(DatabaseObjectType::Function, 'f'), ObjectAction::Drop, null)->statements);
        $this->assertSame(['DROP TRIGGER [dbo].[tr]]x]'], $planner->planAction($trigger, ObjectAction::Drop, null)->statements);
        $this->assertSame(['ENABLE TRIGGER [dbo].[tr]]x] ON [dbo].[t]'], $planner->planAction($trigger, ObjectAction::Enable, null)->statements);
        $this->assertSame(['DISABLE TRIGGER [dbo].[tr]]x] ON [dbo].[t]'], $planner->planAction($trigger, ObjectAction::Disable, null)->statements);
        $this->assertTrue($planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Drop, null)->destructive());
        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Rename, 'w'));

        $table = new TableReference('t', 'dbo', 'shop');
        $this->assertSame(['UPDATE STATISTICS [dbo].[t]'], $planner->planMaintenance($table, MaintenanceAction::Analyze)->statements);
        $optimize = $planner->planMaintenance($table, MaintenanceAction::Optimize);
        $this->assertSame(['ALTER INDEX ALL ON [dbo].[t] REBUILD'], $optimize->statements);
        $this->assertSame(['rebuild_locks'], array_map(static fn ($w): string => $w->code, $optimize->warnings));
        $this->assertRefused('unsupported_change', fn () => $planner->planMaintenance($table, MaintenanceAction::Vacuum));
    }
}
