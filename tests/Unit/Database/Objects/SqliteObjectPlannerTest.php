<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Objects;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Drivers\SQLite\SqliteObjectPlanner;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementParser;
use PHPUnit\Framework\TestCase;

final class SqliteObjectPlannerTest extends TestCase
{
    private function planner(): SqliteObjectPlanner
    {
        return new SqliteObjectPlanner(static fn (string $identifier): string => '"'.str_replace('"', '""', $identifier).'"');
    }

    private static function ref(DatabaseObjectType $kind, string $name, ?string $table = null): ObjectReference
    {
        return new ObjectReference('main', null, $kind, $name, $table);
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

    public function test_view_and_trigger_edit_drop_then_create_atomically(): void
    {
        $parser = CreateStatementParser::for(DatabaseType::SQLite);
        $view = $parser->parse('CREATE VIEW v AS SELECT 1');
        $plan = $this->planner()->planSave(self::ref(DatabaseObjectType::View, 'v'), 'old', self::ref(DatabaseObjectType::View, 'v'), $view);
        $this->assertSame(['DROP VIEW "main"."v"', 'CREATE VIEW v AS SELECT 1'], $plan->statements);
        $this->assertTrue($plan->atomic);

        $trigger = $parser->parse('CREATE TRIGGER "main"."tr" AFTER DELETE ON t BEGIN DELETE FROM x; END');
        $plan = $this->planner()->planSave(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), 'old', self::ref(DatabaseObjectType::Trigger, 'tr', 't'), $trigger);
        $this->assertSame('DROP TRIGGER "main"."tr"', $plan->statements[0]);
    }

    public function test_routines_are_unsupported(): void
    {
        $head = CreateStatementParser::for(DatabaseType::SQLite)->parse('CREATE FUNCTION f() RETURNS int');
        $this->assertRefused('unsupported_change', fn () => $this->planner()->planSave(null, null, self::ref(DatabaseObjectType::Function, 'f'), $head));
    }

    public function test_actions(): void
    {
        $planner = $this->planner();

        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Rename, 'w'));
        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), ObjectAction::Disable, null));
        $this->assertSame(['DROP VIEW "main"."v"'], $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Drop, null)->statements);
        $this->assertSame(['DROP TRIGGER "main"."tr"'], $planner->planAction(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), ObjectAction::Drop, null)->statements);
    }

    public function test_maintenance(): void
    {
        $table = new TableReference('t', null, 'main');

        $this->assertSame(['ANALYZE "main"."t"'], $this->planner()->planMaintenance($table, MaintenanceAction::Analyze)->statements);
        $vacuum = $this->planner()->planMaintenance($table, MaintenanceAction::Vacuum);
        $this->assertSame(['VACUUM "main"'], $vacuum->statements);
        $this->assertFalse($vacuum->atomic);
        $this->assertSame(['whole_database'], array_map(static fn ($warning): string => $warning->code, $vacuum->warnings));
        $this->assertRefused('unsupported_change', fn () => $this->planner()->planMaintenance($table, MaintenanceAction::Optimize));
    }
}
