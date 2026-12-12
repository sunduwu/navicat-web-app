<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Objects;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Drivers\PostgreSQL\PostgreSqlObjectPlanner;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementParser;
use PHPUnit\Framework\TestCase;

final class PostgreSqlObjectPlannerTest extends TestCase
{
    private function planner(): PostgreSqlObjectPlanner
    {
        return new PostgreSqlObjectPlanner(static fn (string $identifier): string => '"'.str_replace('"', '""', $identifier).'"');
    }

    private static function ref(DatabaseObjectType $kind, string $name, ?string $table = null): ObjectReference
    {
        return new ObjectReference('shop', 's', $kind, $name, $table, $kind === DatabaseObjectType::Function || $kind === DatabaseObjectType::Procedure ? $name.'_1' : null);
    }

    private function save(?ObjectReference $existing, string $sql, ?string $identity = null): ObjectSavePlan
    {
        $head = CreateStatementParser::for(DatabaseType::PostgreSQL)->parse($sql);
        $target = new ObjectReference('shop', 's', $head->kind, $head->name, $head->triggerTable);

        return $this->planner()->planSave($existing, $existing === null ? null : 'old definition', $target, $head, $identity);
    }

    /**
     * @param  list<string>  $codes
     */
    private function assertWarnings(array $codes, ObjectSavePlan $plan): void
    {
        $this->assertSame($codes, array_map(static fn ($warning): string => $warning->code, $plan->warnings));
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

    public function test_qualified_name_is_required(): void
    {
        $this->assertRefused('invalid_statement', fn () => $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE OR REPLACE VIEW v AS SELECT 1'));
        $this->assertRefused('invalid_statement', fn () => $this->save(null, 'CREATE FUNCTION f() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$'));
        $this->assertRefused('invalid_statement', fn () => $this->save(null, 'CREATE TRIGGER t BEFORE INSERT ON tab FOR EACH ROW EXECUTE FUNCTION s.f()'));
    }

    public function test_or_replace_with_same_name_is_replaced_in_place(): void
    {
        $sql = 'CREATE OR REPLACE FUNCTION s.f(a integer) RETURNS integer LANGUAGE sql AS $$ SELECT a + 1 $$';
        $plan = $this->save(self::ref(DatabaseObjectType::Function, 'f'), $sql, 'a integer');

        $this->assertSame([$sql], $plan->statements);
        $this->assertSame('replace', $plan->path);
        $this->assertTrue($plan->atomic);
        $this->assertSame('DROP FUNCTION "s"."f"(a integer)', $plan->dropOldOverload);
        $this->assertWarnings(['replace_in_place'], $plan);

        $view = $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE OR REPLACE VIEW s.v AS SELECT 2');
        $this->assertSame(['replace', null], [$view->path, $view->dropOldOverload]);
    }

    public function test_without_or_replace_drops_then_creates(): void
    {
        $plan = $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW s.v AS SELECT 1');
        $this->assertSame(['DROP VIEW "s"."v"', 'CREATE VIEW s.v AS SELECT 1'], $plan->statements);
        $this->assertSame('drop_create', $plan->path);
        $this->assertTrue($plan->atomic);

        $this->assertWarnings(['grants_dropped'], $plan);

        $procedure = $this->save(self::ref(DatabaseObjectType::Procedure, 'p'), 'CREATE PROCEDURE s.p(x int) LANGUAGE sql AS $$ SELECT 1 $$', 'x integer');
        $this->assertSame('DROP PROCEDURE "s"."p"(x integer)', $procedure->statements[0]);
    }

    public function test_materialized_view_always_drop_create(): void
    {
        $plan = $this->save(self::ref(DatabaseObjectType::MaterializedView, 'mv'), 'CREATE MATERIALIZED VIEW s.mv AS SELECT 1');

        $this->assertSame(['DROP MATERIALIZED VIEW "s"."mv"', 'CREATE MATERIALIZED VIEW s.mv AS SELECT 1'], $plan->statements);
        $this->assertWarnings(['data_recomputed'], $plan);
    }

    public function test_trigger_edit(): void
    {
        $existing = self::ref(DatabaseObjectType::Trigger, 't', 'tab');
        $plain = $this->save($existing, 'CREATE TRIGGER t BEFORE INSERT ON s.tab FOR EACH ROW EXECUTE FUNCTION s.f()');
        $this->assertSame('DROP TRIGGER "t" ON "s"."tab"', $plain->statements[0]);

        $replace = $this->save($existing, 'CREATE OR REPLACE TRIGGER t BEFORE INSERT ON s.tab FOR EACH ROW EXECUTE FUNCTION s.f()');
        $this->assertSame(['replace', 1], [$replace->path, count($replace->statements)]);
    }

    public function test_new_object(): void
    {
        $plan = $this->save(null, 'CREATE VIEW s.v AS SELECT 1');

        $this->assertSame(['CREATE VIEW s.v AS SELECT 1'], $plan->statements);
        $this->assertSame('create', $plan->path);
        $this->assertSame([], $plan->warnings);
    }

    public function test_name_change_creates_a_copy(): void
    {
        $plan = $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE OR REPLACE VIEW s.w AS SELECT 1');

        $this->assertSame(['CREATE OR REPLACE VIEW s.w AS SELECT 1'], $plan->statements);
        $this->assertSame('copy', $plan->path);
        $this->assertWarnings(['creates_copy'], $plan);
    }

    public function test_wrong_kind_or_schema_is_refused(): void
    {
        $this->assertRefused('wrong_object', fn () => $this->planner()->planSave(
            self::ref(DatabaseObjectType::View, 'v'),
            'old',
            self::ref(DatabaseObjectType::View, 'v'),
            CreateStatementParser::for(DatabaseType::PostgreSQL)->parse('CREATE FUNCTION s.v() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$'),
            null,
        ));
        $this->assertRefused('wrong_object', fn () => $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE OR REPLACE VIEW other.v AS SELECT 1'));
        $this->assertRefused('wrong_object', fn () => $this->planner()->planSave(
            self::ref(DatabaseObjectType::Trigger, 't', 'tab'),
            'old',
            self::ref(DatabaseObjectType::Trigger, 't', 'tab'),
            CreateStatementParser::for(DatabaseType::PostgreSQL)->parse('CREATE TRIGGER t BEFORE INSERT ON s.other FOR EACH ROW EXECUTE FUNCTION s.f()'),
            null,
        ));
    }

    public function test_actions(): void
    {
        $planner = $this->planner();
        $statement = static fn ($plan): string => $plan->statements[0];

        $this->assertSame('ALTER VIEW "s"."v" RENAME TO "w"', $statement($planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Rename, 'w', null)));
        $this->assertSame('ALTER MATERIALIZED VIEW "s"."mv" RENAME TO "m2"', $statement($planner->planAction(self::ref(DatabaseObjectType::MaterializedView, 'mv'), ObjectAction::Rename, 'm2', null)));
        $this->assertSame('ALTER FUNCTION "s"."f"(a integer) RENAME TO "g"', $statement($planner->planAction(self::ref(DatabaseObjectType::Function, 'f'), ObjectAction::Rename, 'g', 'a integer')));
        $this->assertSame('ALTER PROCEDURE "s"."p"() RENAME TO "q"', $statement($planner->planAction(self::ref(DatabaseObjectType::Procedure, 'p'), ObjectAction::Rename, 'q', '')));
        $this->assertSame('ALTER TRIGGER "t" ON "s"."tab" RENAME TO "u"', $statement($planner->planAction(self::ref(DatabaseObjectType::Trigger, 't', 'tab'), ObjectAction::Rename, 'u', null)));

        $drop = $planner->planAction(self::ref(DatabaseObjectType::Function, 'f'), ObjectAction::Drop, null, 'a integer');
        $this->assertSame('DROP FUNCTION "s"."f"(a integer)', $statement($drop));
        $this->assertTrue($drop->destructive());
        $this->assertSame('DROP VIEW "s"."v"', $statement($planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Drop, null, null)));
        $this->assertSame('DROP MATERIALIZED VIEW "s"."mv"', $statement($planner->planAction(self::ref(DatabaseObjectType::MaterializedView, 'mv'), ObjectAction::Drop, null, null)));
        $this->assertSame('DROP TRIGGER "t" ON "s"."tab"', $statement($planner->planAction(self::ref(DatabaseObjectType::Trigger, 't', 'tab'), ObjectAction::Drop, null, null)));

        $this->assertSame('ALTER TABLE "s"."tab" ENABLE TRIGGER "t"', $statement($planner->planAction(self::ref(DatabaseObjectType::Trigger, 't', 'tab'), ObjectAction::Enable, null, null)));
        $this->assertSame('ALTER TABLE "s"."tab" DISABLE TRIGGER "t"', $statement($planner->planAction(self::ref(DatabaseObjectType::Trigger, 't', 'tab'), ObjectAction::Disable, null, null)));
        $this->assertSame('REFRESH MATERIALIZED VIEW "s"."mv"', $statement($planner->planAction(self::ref(DatabaseObjectType::MaterializedView, 'mv'), ObjectAction::Refresh, null, null)));

        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Enable, null, null));
        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Refresh, null, null));
        $this->assertRefused('invalid_statement', fn () => $planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Rename, ' ', null));
    }

    public function test_maintenance(): void
    {
        $table = new TableReference('t', 's', 'shop');
        $analyze = $this->planner()->planMaintenance($table, MaintenanceAction::Analyze);
        $vacuum = $this->planner()->planMaintenance($table, MaintenanceAction::Vacuum);

        $this->assertSame(['ANALYZE "s"."t"'], $analyze->statements);
        $this->assertSame(['VACUUM "s"."t"'], $vacuum->statements);
        $this->assertFalse($vacuum->atomic);
        $this->assertRefused('unsupported_change', fn () => $this->planner()->planMaintenance($table, MaintenanceAction::Optimize));
    }
}
