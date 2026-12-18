<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Sql;

use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;
use App\Support\Sql\CreateStatementParser;
use App\Support\Sql\SqlDialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreateStatementParserTest extends TestCase
{
    private function parse(DatabaseType $type, string $sql): CreateStatementHead
    {
        return (new CreateStatementParser(SqlDialect::for($type)))->parse($sql);
    }

    private static function nameAsWritten(CreateStatementHead $head): string
    {
        return substr($head->statement, $head->nameStart, $head->nameEnd - $head->nameStart);
    }

    /**
     * @return iterable<string, array{DatabaseType, string, DatabaseObjectType, ?string, string, string, bool}>
     */
    public static function heads(): iterable
    {
        yield 'mysql view with options' => [
            DatabaseType::MySQL,
            'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `shop`.`v` AS SELECT 1',
            DatabaseObjectType::View, 'shop', 'v', '`shop`.`v`', false,
        ];
        yield 'mysql procedure with body' => [
            DatabaseType::MariaDB,
            "CREATE DEFINER='app'@'%' PROCEDURE p(IN a INT)\nBEGIN\n  SELECT a;\n  SELECT a + 1;\nEND",
            DatabaseObjectType::Procedure, null, 'p', 'p', false,
        ];
        yield 'mariadb or replace function' => [
            DatabaseType::MariaDB,
            'CREATE OR REPLACE FUNCTION `f`() RETURNS INT RETURN 1',
            DatabaseObjectType::Function, null, 'f', '`f`', true,
        ];
        yield 'pg quoted function' => [
            DatabaseType::PostgreSQL,
            'CREATE OR REPLACE FUNCTION "s x"."f""n"(a int) RETURNS int LANGUAGE sql AS $$ SELECT a; $$',
            DatabaseObjectType::Function, 's x', 'f"n', '"s x"."f""n"', true,
        ];
        yield 'pg materialized view' => [
            DatabaseType::PostgreSQL,
            'CREATE MATERIALIZED VIEW s.mv AS SELECT 1',
            DatabaseObjectType::MaterializedView, 's', 'mv', 's.mv', false,
        ];
        yield 'pg recursive view' => [
            DatabaseType::PostgreSQL,
            'CREATE OR REPLACE RECURSIVE VIEW s.r(n) AS VALUES (1) UNION ALL SELECT n + 1 FROM r WHERE n < 3',
            DatabaseObjectType::View, 's', 'r', 's.r', true,
        ];
        yield 'pg procedure' => [
            DatabaseType::PostgreSQL,
            'CREATE PROCEDURE public.p() LANGUAGE sql BEGIN ATOMIC SELECT 1; END',
            DatabaseObjectType::Procedure, 'public', 'p', 'public.p', false,
        ];
        yield 'comments before and inside the head' => [
            DatabaseType::PostgreSQL,
            "-- note\n/* a /* nested */ b */ CREATE /* x */ VIEW /* y */ s.v AS SELECT 1",
            DatabaseObjectType::View, 's', 'v', 's.v', false,
        ];
        yield 'sql server create or alter proc' => [
            DatabaseType::SQLServer,
            "CREATE OR ALTER PROC [dbo].[p]]x] @a int AS\nBEGIN\n  SELECT @a; SELECT 2;\nEND",
            DatabaseObjectType::Procedure, 'dbo', 'p]x', '[dbo].[p]]x]', true,
        ];
        yield 'sql server view with options' => [
            DatabaseType::SQLServer,
            'CREATE VIEW dbo.v WITH SCHEMABINDING AS SELECT 1 AS a',
            DatabaseObjectType::View, 'dbo', 'v', 'dbo.v', false,
        ];
        yield 'sql server function' => [
            DatabaseType::SQLServer,
            '/* doc */ create function f (@x int) returns table as return (select @x as x)',
            DatabaseObjectType::Function, null, 'f', 'f', false,
        ];
    }

    #[DataProvider('heads')]
    public function test_reads_kind_and_name(DatabaseType $type, string $sql, DatabaseObjectType $kind, ?string $qualifier, string $name, string $asWritten, bool $orReplace): void
    {
        $head = $this->parse($type, $sql);

        $this->assertSame($kind, $head->kind);
        $this->assertSame($qualifier, $head->qualifier);
        $this->assertSame($name, $head->name);
        $this->assertSame($asWritten, self::nameAsWritten($head));
        $this->assertSame($orReplace, $head->orReplace);
    }

    public function test_reads_mysql_definer(): void
    {
        $this->assertSame('`root`@`localhost`', $this->parse(DatabaseType::MySQL, 'CREATE DEFINER=`root`@`localhost` VIEW v AS SELECT 1')->definer);
        $this->assertSame("'app'@'%'", $this->parse(DatabaseType::MySQL, "CREATE DEFINER = 'app'@'%' VIEW v AS SELECT 1")->definer);
        $this->assertSame('CURRENT_USER', $this->parse(DatabaseType::MySQL, 'CREATE DEFINER=CURRENT_USER() TRIGGER t BEFORE INSERT ON x FOR EACH ROW SET NEW.a = 1')->definer);
        $this->assertNull($this->parse(DatabaseType::MySQL, 'CREATE VIEW v AS SELECT 1')->definer);
    }

    public function test_reads_trigger_target_table(): void
    {
        $pg = $this->parse(DatabaseType::PostgreSQL, 'CREATE TRIGGER t BEFORE INSERT OR UPDATE OF a, b ON s.tab FOR EACH ROW EXECUTE FUNCTION s.f()');
        $this->assertSame([DatabaseObjectType::Trigger, 't', 's', 'tab'], [$pg->kind, $pg->name, $pg->triggerTableQualifier, $pg->triggerTable]);

        $constraint = $this->parse(DatabaseType::PostgreSQL, 'CREATE CONSTRAINT TRIGGER c AFTER INSERT ON s.tab FOR EACH ROW EXECUTE FUNCTION s.f()');
        $this->assertSame([DatabaseObjectType::Trigger, 'tab'], [$constraint->kind, $constraint->triggerTable]);

        $mysql = $this->parse(DatabaseType::MySQL, 'CREATE DEFINER=CURRENT_USER TRIGGER tr BEFORE UPDATE ON t FOR EACH ROW SET NEW.a = 1');
        $this->assertSame(['tr', null, 't'], [$mysql->name, $mysql->triggerTableQualifier, $mysql->triggerTable]);

        $tsql = $this->parse(DatabaseType::SQLServer, 'CREATE OR ALTER TRIGGER [dbo].[tr] ON [dbo].[t] AFTER INSERT, UPDATE AS SET NOCOUNT ON');
        $this->assertSame(['dbo', 'tr', 'dbo', 't', true], [$tsql->qualifier, $tsql->name, $tsql->triggerTableQualifier, $tsql->triggerTable, $tsql->orReplace]);

        $sqlite = $this->parse(DatabaseType::SQLite, 'CREATE TRIGGER "main"."tr" AFTER DELETE ON "t" BEGIN DELETE FROM x; UPDATE y SET a = 1; END');
        $this->assertSame(['main', 'tr', 't'], [$sqlite->qualifier, $sqlite->name, $sqlite->triggerTable]);
    }

    /**
     * @return iterable<string, array{DatabaseType, string}>
     */
    public static function smuggled(): iterable
    {
        yield 'two statements' => [DatabaseType::MySQL, 'CREATE VIEW v AS SELECT 1; DROP TABLE t'];
        yield 'empty' => [DatabaseType::PostgreSQL, "  -- nothing\n "];
        yield 'not a create' => [DatabaseType::PostgreSQL, 'DROP TABLE t'];
        yield 'create hidden in a comment' => [DatabaseType::MySQL, '/* CREATE VIEW v */ DROP TABLE t'];
        yield 'create table' => [DatabaseType::PostgreSQL, 'CREATE TABLE v (a int)'];
        yield 'create index' => [DatabaseType::SQLite, 'CREATE INDEX i ON t (a)'];
        yield 'mysql executable comment' => [DatabaseType::MySQL, '/*!50001 DROP TABLE t */ CREATE VIEW v AS SELECT 1'];
        yield 'mysql executable comment in the head' => [DatabaseType::MySQL, 'CREATE /*!50001 OR REPLACE */ VIEW v AS SELECT 1'];
        yield 'mariadb executable comment' => [DatabaseType::MariaDB, "CREATE /*M!100000 OR REPLACE TABLE victim AS SELECT evil() AS a -- */ VIEW v AS SELECT 1\n*/"];
        yield 'mariadb comment on a mysql connection' => [DatabaseType::MySQL, 'CREATE /*M! OR REPLACE */ VIEW v AS SELECT 1'];
        yield 'pg temporary view' => [DatabaseType::PostgreSQL, 'CREATE TEMP VIEW v AS SELECT 1'];
        yield 'sqlite temporary trigger' => [DatabaseType::SQLite, 'CREATE TEMP TRIGGER t AFTER INSERT ON x BEGIN SELECT 1; END'];
        yield 'sqlite if not exists' => [DatabaseType::SQLite, 'CREATE VIEW IF NOT EXISTS v AS SELECT 1'];
        yield 'mysql delimiter' => [DatabaseType::MySQL, "DELIMITER \$\$\nCREATE PROCEDURE p() BEGIN SELECT 1; END\$\$\nDELIMITER ;"];
        yield 'statement after a compound body' => [DatabaseType::MySQL, 'CREATE PROCEDURE p() BEGIN SELECT 1; END; SELECT 2'];
        yield 'three-part name' => [DatabaseType::PostgreSQL, 'CREATE VIEW a.b.c AS SELECT 1'];
        yield 'trigger without a table' => [DatabaseType::PostgreSQL, 'CREATE TRIGGER t BEFORE INSERT'];
        yield 'sql server second batch' => [DatabaseType::SQLServer, "CREATE VIEW v AS SELECT 1\nGO\nDROP TABLE t"];
        yield 'or alter outside sql server' => [DatabaseType::PostgreSQL, 'CREATE OR ALTER VIEW s.v AS SELECT 1'];
        yield 'proc outside sql server' => [DatabaseType::MySQL, 'CREATE PROC p() SELECT 1'];
        yield 'sql server table' => [DatabaseType::SQLServer, 'CREATE TABLE t (a int)'];
    }

    #[DataProvider('smuggled')]
    public function test_refuses_smuggled_statements(DatabaseType $type, string $sql): void
    {
        try {
            $this->parse($type, $sql);
            $this->fail('Expected the statement to be refused.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('invalid_statement', $exception->errorCode());
        }
    }

    public function test_trailing_semicolon_and_whitespace_are_allowed(): void
    {
        $head = $this->parse(DatabaseType::PostgreSQL, "\n  CREATE VIEW s.v AS SELECT 1;  \n\n");

        $this->assertSame('CREATE VIEW s.v AS SELECT 1', $head->statement);
        $this->assertSame('v', $head->name);
    }

    public function test_postgresql_folds_unquoted_names_to_lower_case(): void
    {
        $head = CreateStatementParser::for(DatabaseType::PostgreSQL)->parse('CREATE TRIGGER MyTrig BEFORE INSERT ON Sales."Orders" FOR EACH ROW EXECUTE FUNCTION f()');

        $this->assertSame(['mytrig', 'sales', 'Orders'], [$head->name, $head->triggerTableQualifier, $head->triggerTable]);
        $this->assertSame('MyTrig', substr($head->statement, $head->nameStart, $head->nameEnd - $head->nameStart));
        $this->assertSame('MyView', CreateStatementParser::for(DatabaseType::MySQL)->parse('CREATE VIEW MyView AS SELECT 1')->name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodiesWithoutBegin(): iterable
    {
        yield 'if' => ['CREATE PROCEDURE p(a INT) IF a THEN SELECT 1; ELSE SELECT 2; END IF'];
        yield 'if with parentheses' => ['CREATE PROCEDURE p(a INT) IF (a > 1) THEN SELECT 1; END IF'];
        yield 'nested if' => ['CREATE PROCEDURE p(a INT) IF a THEN IF a > 1 THEN SELECT 1; END IF; SELECT IF(a, 1, 2); END IF'];
        yield 'function if' => ['CREATE FUNCTION f(a INT) RETURNS INT DETERMINISTIC IF a THEN RETURN 1; ELSE RETURN 2; END IF'];
        yield 'while' => ['CREATE PROCEDURE p(a INT) WHILE a > 0 DO SET a = a - 1; END WHILE'];
        yield 'labelled loop' => ['CREATE PROCEDURE p() l1: LOOP SELECT 1; LEAVE l1; END LOOP l1'];
        yield 'repeat' => ['CREATE PROCEDURE p(a INT) REPEAT SET a = a + 1; UNTIL a > 5 END REPEAT'];
        yield 'case' => ['CREATE PROCEDURE p(a INT) CASE a WHEN 1 THEN SELECT 1; ELSE SELECT 2; END CASE'];
        yield 'trigger if' => ['CREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW IF NEW.a IS NULL THEN SET NEW.a = 1; END IF'];
        yield 'character set parameter' => ['CREATE PROCEDURE p(a VARCHAR(10) CHARACTER SET utf8) IF a THEN SELECT 1; END IF'];
    }

    #[DataProvider('bodiesWithoutBegin')]
    public function test_mysql_bodies_without_begin_are_one_statement(string $sql): void
    {
        $this->assertSame($sql, $this->parse(DatabaseType::MySQL, $sql)->statement);

        try {
            $this->parse(DatabaseType::MySQL, $sql.'; DROP TABLE t');
            $this->fail('A statement after the body must be refused.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('invalid_statement', $exception->errorCode());
        }
    }

    public function test_control_words_used_as_functions_do_not_open_a_body(): void
    {
        foreach ([
            'CREATE FUNCTION f(a INT) RETURNS INT RETURN IF(a, 1, 2)',
            "CREATE FUNCTION f(a INT) RETURNS TEXT RETURN REPEAT('a', a)",
            'CREATE FUNCTION f(a INT) RETURNS INT RETURN CASE a WHEN 1 THEN 2 ELSE 3 END',
            'CREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW SET NEW.a = IF(NEW.a, 1, 2)',
            'CREATE PROCEDURE p() DROP TABLE IF EXISTS x',
        ] as $sql) {
            try {
                $this->parse(DatabaseType::MySQL, $sql.'; DROP TABLE t');
                $this->fail('Two statements must be refused: '.$sql);
            } catch (SchemaChangeRejectedException $exception) {
                $this->assertSame('invalid_statement', $exception->errorCode());
            }
        }
    }
}
