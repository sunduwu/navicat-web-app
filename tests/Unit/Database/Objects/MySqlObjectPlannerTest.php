<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Objects;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Drivers\MySQL\MySqlObjectPlanner;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySqlObjectPlannerTest extends TestCase
{
    private const TEMP = '__dbstudio_tmp_0123456789abcdef';

    private function planner(): MySqlObjectPlanner
    {
        return new MySqlObjectPlanner(
            static fn (string $identifier): string => '`'.str_replace('`', '``', $identifier).'`',
            static fn (): string => self::TEMP,
        );
    }

    private static function ref(DatabaseObjectType $kind, string $name, ?string $table = null): ObjectReference
    {
        return new ObjectReference('db', null, $kind, $name, $table);
    }

    private function save(?ObjectReference $existing, string $sql): ObjectSavePlan
    {
        $head = CreateStatementParser::for(DatabaseType::MySQL)->parse($sql);
        $target = new ObjectReference('db', null, $head->kind, $head->name, $head->triggerTable);

        return $this->planner()->planSave($existing, $existing === null ? null : 'ORIGINAL', $target, $head);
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

    /**
     * @return iterable<string, array{DatabaseObjectType, string, string, string, string}>
     */
    public static function checkedKinds(): iterable
    {
        yield 'view' => [
            DatabaseObjectType::View,
            'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` VIEW `db`.`v` AS SELECT 1',
            'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` VIEW `db`.`'.self::TEMP.'` AS SELECT 1',
            'VIEW',
            'v',
        ];
        yield 'procedure' => [
            DatabaseObjectType::Procedure,
            "CREATE PROCEDURE p()\nBEGIN\n  SELECT 1;\nEND",
            'CREATE PROCEDURE `db`.`'.self::TEMP."`()\nBEGIN\n  SELECT 1;\nEND",
            'PROCEDURE',
            'p',
        ];
        yield 'function' => [
            DatabaseObjectType::Function,
            'CREATE FUNCTION `f`() RETURNS INT DETERMINISTIC RETURN 1',
            'CREATE FUNCTION `db`.`'.self::TEMP.'`() RETURNS INT DETERMINISTIC RETURN 1',
            'FUNCTION',
            'f',
        ];
    }

    #[DataProvider('checkedKinds')]
    public function test_view_edit_checks_a_temporary_copy_first(DatabaseObjectType $kind, string $sql, string $temporary, string $keyword, string $name): void
    {
        $plan = $this->save(self::ref($kind, $name), $sql);

        $this->assertSame([
            $temporary,
            "DROP {$keyword} `db`.`".self::TEMP.'`',
            "DROP {$keyword} `db`.`{$name}`",
            $sql,
        ], $plan->statements);
        $this->assertSame(2, $plan->dropIndex);
        $this->assertSame(['ORIGINAL'], $plan->restore);
        $this->assertSame(["DROP {$keyword} IF EXISTS `db`.`".self::TEMP.'`'], $plan->cleanup);
        $this->assertFalse($plan->atomic);
        $this->assertSame('drop_create', $plan->path);
        $this->assertSame(
            $kind === DatabaseObjectType::View ? ['non_atomic'] : ['non_atomic', 'grants_dropped'],
            array_map(static fn ($warning): string => $warning->code, $plan->warnings),
        );
    }

    public function test_trigger_edit_has_no_temporary_copy(): void
    {
        $sql = 'CREATE DEFINER=CURRENT_USER TRIGGER tr BEFORE INSERT ON t FOR EACH ROW SET NEW.a = 1';
        $plan = $this->save(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), $sql);

        $this->assertSame(['DROP TRIGGER `db`.`tr`', $sql], $plan->statements);
        $this->assertSame(0, $plan->dropIndex);
        $this->assertSame([], $plan->cleanup);
        $this->assertSame(['ORIGINAL'], $plan->restore);
        $this->assertFalse($plan->atomic);
    }

    public function test_unqualified_name_is_the_location_database(): void
    {
        $this->assertSame('drop_create', $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW v AS SELECT 1')->path);
        $this->assertSame('drop_create', $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW DB.V AS SELECT 1')->path);
        $this->assertRefused('wrong_object', fn () => $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW other.v AS SELECT 1'));
        $this->assertRefused('wrong_object', fn () => $this->save(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), 'CREATE TRIGGER tr BEFORE INSERT ON other.t FOR EACH ROW SET NEW.a = 1'));
        $this->assertRefused('wrong_object', fn () => $this->save(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), 'CREATE TRIGGER tr BEFORE INSERT ON u FOR EACH ROW SET NEW.a = 1'));
    }

    public function test_new_object_and_copy(): void
    {
        $new = $this->save(null, 'CREATE VIEW v AS SELECT 1');
        $this->assertSame([['CREATE VIEW v AS SELECT 1'], 'create', [], null], [$new->statements, $new->path, $new->restore, $new->dropIndex]);

        $copy = $this->save(self::ref(DatabaseObjectType::View, 'v'), 'CREATE VIEW w AS SELECT 1');
        $this->assertSame([['CREATE VIEW w AS SELECT 1'], 'copy', [], null], [$copy->statements, $copy->path, $copy->restore, $copy->dropIndex]);
    }

    public function test_actions(): void
    {
        $planner = $this->planner();
        $statement = static fn ($plan): string => $plan->statements[0];

        $this->assertSame('RENAME TABLE `db`.`v` TO `db`.`w`', $statement($planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Rename, 'w')));
        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::Procedure, 'p'), ObjectAction::Rename, 'q'));
        $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), ObjectAction::Rename, 'u'));

        $this->assertSame('DROP VIEW `db`.`v`', $statement($planner->planAction(self::ref(DatabaseObjectType::View, 'v'), ObjectAction::Drop, null)));
        $this->assertSame('DROP PROCEDURE `db`.`p`', $statement($planner->planAction(self::ref(DatabaseObjectType::Procedure, 'p'), ObjectAction::Drop, null)));
        $this->assertSame('DROP FUNCTION `db`.`f`', $statement($planner->planAction(self::ref(DatabaseObjectType::Function, 'f'), ObjectAction::Drop, null)));
        $drop = $planner->planAction(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), ObjectAction::Drop, null);
        $this->assertSame('DROP TRIGGER `db`.`tr`', $statement($drop));
        $this->assertTrue($drop->destructive());

        foreach ([ObjectAction::Enable, ObjectAction::Disable, ObjectAction::Refresh] as $action) {
            $this->assertRefused('unsupported_change', fn () => $planner->planAction(self::ref(DatabaseObjectType::Trigger, 'tr', 't'), $action, null));
        }
    }

    public function test_maintenance(): void
    {
        $table = new TableReference('t', null, 'db');

        $this->assertSame(['ANALYZE TABLE `db`.`t`'], $this->planner()->planMaintenance($table, MaintenanceAction::Analyze)->statements);
        $this->assertSame(['OPTIMIZE TABLE `db`.`t`'], $this->planner()->planMaintenance($table, MaintenanceAction::Optimize)->statements);
        $this->assertRefused('unsupported_change', fn () => $this->planner()->planMaintenance($table, MaintenanceAction::Vacuum));
    }

    public function test_definer_allowed(): void
    {
        $plain = ['GRANT USAGE ON *.* TO `app`@`%`', 'GRANT ALL PRIVILEGES ON `shop`.* TO `app`@`%`'];

        $this->assertTrue(MySqlObjectPlanner::definerAllowed(null, 'app@%', $plain));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed('CURRENT_USER', 'app@%', $plain));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed('`app`@`%`', 'app@%', $plain));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed("'app'@'LocalHost'", 'app@localhost', $plain));
        $this->assertFalse(MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', $plain));
        $this->assertFalse(MySqlObjectPlanner::definerAllowed('`App`@`%`', 'app@%', $plain));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', ['GRANT SELECT, SUPER ON *.* TO `app`@`%`']));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', ['GRANT ALL PRIVILEGES ON *.* TO `app`@`%` WITH GRANT OPTION']));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', ['GRANT SET_USER_ID ON *.* TO `app`@`%`']));
        $this->assertTrue(MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', ['GRANT SET_ANY_DEFINER ON *.* TO `app`@`%`']));
        $this->assertFalse(MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', ['GRANT SUPER_READ_ONLY ON *.* TO `app`@`%`']));
    }

    public function test_definer_privilege_depends_on_the_mariadb_version(): void
    {
        $allowed = static fn (string $privilege, ?string $mariaDb): bool => MySqlObjectPlanner::definerAllowed('`root`@`localhost`', 'app@%', ["GRANT SELECT, {$privilege} ON *.* TO `app`@`%`"], $mariaDb);

        $this->assertTrue($allowed('SUPER', '10.1.21'));
        $this->assertFalse($allowed('SET USER', '10.1.21'));
        $this->assertTrue($allowed('SUPER', '10.6.4'));
        $this->assertTrue($allowed('SET USER', '10.6.4'));
        $this->assertFalse($allowed('SUPER', '11.0.2'));
        $this->assertTrue($allowed('SET USER', '11.0.2'));
        $this->assertTrue($allowed('ALL PRIVILEGES', '11.0.2'));
        $this->assertFalse($allowed('SET_USER_ID', '11.0.2'));
        $this->assertFalse($allowed('SET USER', null));
    }

    public function test_the_temporary_name_is_the_same_for_the_same_save(): void
    {
        $planner = new MySqlObjectPlanner(static fn (string $identifier): string => '`'.$identifier.'`', MySqlObjectPlanner::tempName(...));
        $plan = static function (string $sql) use ($planner): ObjectSavePlan {
            $head = CreateStatementParser::for(DatabaseType::MySQL)->parse($sql);

            return $planner->planSave(self::ref(DatabaseObjectType::View, 'v'), 'ORIGINAL', new ObjectReference('db', null, $head->kind, $head->name), $head);
        };

        $this->assertSame($plan('CREATE VIEW v AS SELECT 1')->hash(), $plan('CREATE VIEW v AS SELECT 1')->hash());
        $this->assertNotSame($plan('CREATE VIEW v AS SELECT 1')->statements[1], $plan('CREATE VIEW v AS SELECT 2')->statements[1]);
        $this->assertMatchesRegularExpression('/^DROP VIEW `db`\.`__dbstudio_tmp_[0-9a-f]{16}`$/', $plan('CREATE VIEW v AS SELECT 1')->statements[1]);
    }
}
