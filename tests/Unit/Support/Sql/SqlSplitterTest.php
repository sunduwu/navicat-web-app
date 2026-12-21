<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Sql;

use App\Enums\DatabaseType;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;
use App\Support\Sql\SqlStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlSplitterTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function split(DatabaseType $type, string $sql): array
    {
        return array_map(
            static fn (SqlStatement $statement): string => $statement->sql,
            (new SqlSplitter(SqlDialect::for($type)))->split($sql),
        );
    }

    public function test_splits_on_semicolons_and_drops_empty_statements_and_comments(): void
    {
        $sql = "SELECT 1;\n\n  SELECT 2 ;;\n-- only a comment\n;\n/* block */ SELECT 3";

        $this->assertSame(['SELECT 1', 'SELECT 2', 'SELECT 3'], self::split(DatabaseType::PostgreSQL, $sql));
    }

    /**
     * @return array<string, array{DatabaseType, string, list<string>}>
     */
    public static function quoting(): array
    {
        return [
            'single quotes with doubled quote' => [DatabaseType::PostgreSQL, "SELECT 'a;''b'; SELECT 2", ["SELECT 'a;''b'", 'SELECT 2']],
            'mysql backslash escape' => [DatabaseType::MySQL, "SELECT 'it\\'s; ok'; SELECT 2", ["SELECT 'it\\'s; ok'", 'SELECT 2']],
            'mysql double-quoted string' => [DatabaseType::MariaDB, 'SELECT "a;\\"b"; SELECT 2', ['SELECT "a;\\"b"', 'SELECT 2']],
            'postgres has no backslash escape' => [DatabaseType::PostgreSQL, "SELECT 'a\\'; SELECT 2", ["SELECT 'a\\'", 'SELECT 2']],
            'postgres E string' => [DatabaseType::PostgreSQL, "SELECT E'a\\';b'; SELECT 2", ["SELECT E'a\\';b'", 'SELECT 2']],
            'backtick identifier' => [DatabaseType::MySQL, 'SELECT `a;b` FROM t; SELECT 2', ['SELECT `a;b` FROM t', 'SELECT 2']],
            'bracket identifier' => [DatabaseType::SQLite, 'SELECT [a;b] FROM t; SELECT 2', ['SELECT [a;b] FROM t', 'SELECT 2']],
            'quoted identifier' => [DatabaseType::PostgreSQL, 'SELECT "a;""b" FROM t; SELECT 2', ['SELECT "a;""b" FROM t', 'SELECT 2']],
            'dollar quotes' => [DatabaseType::PostgreSQL, "DO \$\$ BEGIN RAISE NOTICE 'x;'; END \$\$; SELECT 2", ["DO \$\$ BEGIN RAISE NOTICE 'x;'; END \$\$", 'SELECT 2']],
            'tagged dollar quotes' => [DatabaseType::PostgreSQL, 'SELECT $fn$ a $$ ; b $fn$; SELECT 2', ['SELECT $fn$ a $$ ; b $fn$', 'SELECT 2']],
            'positional parameter is not a quote' => [DatabaseType::PostgreSQL, 'PREPARE p AS SELECT $1; SELECT 2', ['PREPARE p AS SELECT $1', 'SELECT 2']],
            'unterminated string runs to the end' => [DatabaseType::PostgreSQL, "SELECT 'a; SELECT 2", ["SELECT 'a; SELECT 2"]],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('quoting')]
    public function test_delimiters_inside_quotes_do_not_split(DatabaseType $type, string $sql, array $expected): void
    {
        $this->assertSame($expected, self::split($type, $sql));
    }

    /**
     * @return array<string, array{DatabaseType, string, list<string>}>
     */
    public static function comments(): array
    {
        return [
            'dash comment' => [DatabaseType::PostgreSQL, "SELECT 1 -- a;b\n; SELECT 2", ['SELECT 1', 'SELECT 2']],
            'mysql needs a space after dashes' => [DatabaseType::MySQL, 'SELECT 1--1; SELECT 2', ['SELECT 1--1', 'SELECT 2']],
            'mysql hash comment' => [DatabaseType::MySQL, "SELECT 1 # x;y\n; SELECT 2", ['SELECT 1', 'SELECT 2']],
            'hash is not a comment on postgres' => [DatabaseType::PostgreSQL, 'SELECT 1 # 2; SELECT 3', ['SELECT 1 # 2', 'SELECT 3']],
            'block comment' => [DatabaseType::SQLite, 'SELECT /* ; */ 1; SELECT 2', ['SELECT /* ; */ 1', 'SELECT 2']],
            'nested block comment' => [DatabaseType::PostgreSQL, 'SELECT /* a /* ; */ ; */ 1; SELECT 2', ['SELECT /* a /* ; */ ; */ 1', 'SELECT 2']],
            'mysql does not nest' => [DatabaseType::MySQL, 'SELECT /* a /* */ 1; SELECT 2', ['SELECT /* a /* */ 1', 'SELECT 2']],
            'mysql executable comment is a statement' => [DatabaseType::MySQL, "/*!40101 SET NAMES utf8 */;\n/* plain */;\nSELECT 1", ['/*!40101 SET NAMES utf8 */', 'SELECT 1']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('comments')]
    public function test_comments(DatabaseType $type, string $sql, array $expected): void
    {
        $this->assertSame($expected, self::split($type, $sql));
    }

    public function test_oracle_sql_statements_lose_their_semicolon(): void
    {
        $this->assertSame(['SELECT 1 FROM dual', 'UPDATE t SET a = 1'], self::split(DatabaseType::Oracle, "SELECT 1 FROM dual;\nUPDATE t SET a = 1;"));
    }

    public function test_oracle_plsql_units_end_at_a_slash_line(): void
    {
        $unit = "CREATE OR REPLACE PROCEDURE p AS\n  x VARCHAR2(10);\nBEGIN\n  x := 'a;b';\n  x := q'[c;d]';\n  BEGIN NULL; END;\nEND;";

        $this->assertSame([$unit, 'SELECT 1 FROM dual'], self::split(DatabaseType::Oracle, $unit."\n/\nSELECT 1 FROM dual;"));
        // The slash line may carry spaces; CRLF line ends.
        $this->assertSame(['BEGIN NULL; END;', 'SELECT 2 FROM dual'], self::split(DatabaseType::Oracle, "BEGIN NULL; END;\r\n  /  \r\nSELECT 2 FROM dual"));
        $this->assertSame(
            ["CREATE OR REPLACE PACKAGE BODY pk AS\n  PROCEDURE a IS BEGIN NULL; END;\nEND pk;", "CREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW\nBEGIN\n  :NEW.a := 1;\nEND;"],
            self::split(DatabaseType::Oracle, "CREATE OR REPLACE PACKAGE BODY pk AS\n  PROCEDURE a IS BEGIN NULL; END;\nEND pk;\n/\nCREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW\nBEGIN\n  :NEW.a := 1;\nEND;\n/\n"),
        );
    }

    public function test_oracle_anonymous_block_without_slash_runs_to_the_end(): void
    {
        $this->assertSame(['BEGIN NULL; END;'], self::split(DatabaseType::Oracle, 'BEGIN NULL; END;'));
        $this->assertSame(["DECLARE\n  n NUMBER;\nBEGIN\n  n := 1;\nEND;"], self::split(DatabaseType::Oracle, "DECLARE\n  n NUMBER;\nBEGIN\n  n := 1;\nEND;\n"));
    }

    public function test_oracle_q_quotes_with_other_delimiters(): void
    {
        foreach (["q'{it's;b}'", "q'<it's;b>'", "q'!it's;b!'", "Q'(it's;b)'", "nq'[it's;b]'"] as $literal) {
            $this->assertSame(["SELECT $literal FROM dual", 'SELECT 2 FROM dual'], self::split(DatabaseType::Oracle, "SELECT $literal FROM dual; SELECT 2 FROM dual;"), $literal);
        }
    }

    public function test_a_slash_inside_a_line_is_not_a_terminator(): void
    {
        $this->assertSame(['SELECT 4 / 2 FROM dual'], self::split(DatabaseType::Oracle, 'SELECT 4 / 2 FROM dual;'));
        $this->assertSame(["SELECT 4\n/ 2 FROM dual"], self::split(DatabaseType::Oracle, "SELECT 4\n/ 2 FROM dual;"));
    }

    public function test_oracle_leading_words_skip_comments(): void
    {
        $this->assertSame(['DROP', 'TABLE'], (new SqlSplitter(SqlDialect::for(DatabaseType::Oracle)))->leadingWords("/* x */ -- y\n DROP TABLE t", 2));
    }

    public function test_sql_server_scripts_split_only_on_go_lines(): void
    {
        $this->assertSame(
            ['SELECT 1; SELECT 2', 'SELECT 3'],
            self::split(DatabaseType::SQLServer, "SELECT 1; SELECT 2\nGO\nSELECT 3"),
        );
        $this->assertSame(
            ["CREATE PROCEDURE p AS\nBEGIN\n  SELECT 1;\n  SELECT 2;\nEND", 'EXEC p;'],
            self::split(DatabaseType::SQLServer, "CREATE PROCEDURE p AS\nBEGIN\n  SELECT 1;\n  SELECT 2;\nEND\n  go  \r\nEXEC p;\nGO\n"),
        );
    }

    public function test_go_that_is_not_a_line_of_its_own_does_not_split(): void
    {
        $script = "SELECT 'a\nGO\nb', N'x\nGO\n'\n, [GO]\n-- GO\n/*\nGO\n*/ SELECT 1 AS go\nSELECT 1 GO\nGOTO l";

        $this->assertSame([$script], self::split(DatabaseType::SQLServer, $script));
    }

    public function test_go_with_a_count_repeats_the_batch(): void
    {
        $this->assertSame(
            ['INSERT INTO t DEFAULT VALUES', 'INSERT INTO t DEFAULT VALUES', 'INSERT INTO t DEFAULT VALUES', 'SELECT 1'],
            self::split(DatabaseType::SQLServer, "INSERT INTO t DEFAULT VALUES\nGO 3\nSELECT 1\nGO\nGO\n"),
        );
    }

    public function test_go_batches_keep_their_lines(): void
    {
        $statements = (new SqlSplitter(SqlDialect::for(DatabaseType::SQLServer)))->split("SELECT 1\nGO\n\n  SELECT 2;\n  SELECT 3\nGO");

        $this->assertSame([4, 3, 5, 11], [$statements[1]->startLine, $statements[1]->startColumn, $statements[1]->endLine, $statements[1]->endColumn]);
    }

    public function test_other_engines_ignore_go(): void
    {
        $this->assertSame(["SELECT 1\nGO\nSELECT 2"], self::split(DatabaseType::PostgreSQL, "SELECT 1\nGO\nSELECT 2"));
    }

    public function test_mysql_delimiter_command(): void
    {
        $sql = "DELIMITER \$\$\nCREATE PROCEDURE p()\nBEGIN\n  SELECT 1;\nEND\$\$\nDELIMITER ;\nCALL p();";

        $this->assertSame(["CREATE PROCEDURE p()\nBEGIN\n  SELECT 1;\nEND", 'CALL p()'], self::split(DatabaseType::MySQL, $sql));
    }

    public function test_mysql_routine_bodies_without_delimiter(): void
    {
        $procedure = "CREATE DEFINER=`root`@`localhost` PROCEDURE p(IN n INT)\nlbl: BEGIN\n"
            ."  DECLARE i INT DEFAULT 0;\n"
            ."  IF n > 0 THEN SET i = CASE WHEN n > 1 THEN 2 ELSE 1 END; END IF;\n"
            ."  CASE n WHEN 1 THEN SELECT 1; ELSE SELECT 2; END CASE;\n"
            ."  WHILE i < n DO SET i = i + 1; END WHILE;\n"
            ."  REPEAT SET i = i - 1; UNTIL i = 0 END REPEAT;\n"
            ."  BEGIN SELECT t.end FROM t; END;\n"
            .'END';
        $trigger = 'CREATE TRIGGER trg BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; SET NEW.b = 2; END';

        $this->assertSame(
            [$procedure, $trigger, 'BEGIN', 'INSERT INTO t VALUES (1)', 'COMMIT'],
            self::split(DatabaseType::MySQL, "{$procedure};\n{$trigger};\nBEGIN; INSERT INTO t VALUES (1); COMMIT;"),
        );
    }

    public function test_mysql_single_statement_routine_and_columns_named_like_keywords(): void
    {
        $sql = 'CREATE FUNCTION f(x INT) RETURNS INT DETERMINISTIC RETURN x + 1; '
            .'CREATE TABLE t (event INT, `begin` INT, begin_at INT); '
            .'SELECT CASE WHEN 1 THEN 2 END; SELECT 3';

        $this->assertSame([
            'CREATE FUNCTION f(x INT) RETURNS INT DETERMINISTIC RETURN x + 1',
            'CREATE TABLE t (event INT, `begin` INT, begin_at INT)',
            'SELECT CASE WHEN 1 THEN 2 END',
            'SELECT 3',
        ], self::split(DatabaseType::MySQL, $sql));
    }

    public function test_mariadb_anonymous_block(): void
    {
        $block = 'BEGIN NOT ATOMIC DECLARE x INT; SET x = 1; SELECT x; END';

        $this->assertSame([$block, 'SELECT 2'], self::split(DatabaseType::MariaDB, "{$block}; SELECT 2;"));
    }

    public function test_sqlite_trigger_body(): void
    {
        $trigger = "CREATE TEMP TRIGGER trg AFTER INSERT ON t BEGIN\n  UPDATE t SET a = CASE WHEN new.a IS NULL THEN 0 ELSE new.a END;\n  DELETE FROM u;\nEND";

        $this->assertSame([$trigger, 'SELECT 1'], self::split(DatabaseType::SQLite, "{$trigger};\nSELECT 1"));
    }

    public function test_postgres_begin_atomic_and_transactions(): void
    {
        $function = 'CREATE OR REPLACE FUNCTION f() RETURNS int LANGUAGE sql BEGIN ATOMIC SELECT 1; SELECT 2; END';

        $this->assertSame(
            [$function, 'BEGIN', 'UPDATE t SET a = 1', 'ROLLBACK'],
            self::split(DatabaseType::PostgreSQL, "{$function};\nBEGIN; UPDATE t SET a = 1; ROLLBACK;"),
        );
    }

    public function test_positions_are_one_based_and_count_utf16_units(): void
    {
        $sql = "-- lead\n  SELECT '😀é'; SELECT 2\r\n;\nSELECT\n 3";
        $statements = (new SqlSplitter(SqlDialect::for(DatabaseType::PostgreSQL)))->split($sql);

        $this->assertCount(3, $statements);
        // "SELECT '😀é'" starts at column 3; the emoji is 2 UTF-16 units: 12 units long.
        $this->assertSame(['startLine' => 2, 'startColumn' => 3, 'endLine' => 2, 'endColumn' => 15], $statements[0]->range());
        $this->assertSame(['startLine' => 2, 'startColumn' => 17, 'endLine' => 2, 'endColumn' => 25], $statements[1]->range());
        $this->assertSame(['startLine' => 4, 'startColumn' => 1, 'endLine' => 5, 'endColumn' => 3], $statements[2]->range());
    }

    public function test_statement_at_cursor(): void
    {
        $statements = (new SqlSplitter(SqlDialect::for(DatabaseType::MySQL)))->split("SELECT 1;\n\nSELECT 2;\nSELECT 3");

        $this->assertSame('SELECT 1', SqlSplitter::statementAt($statements, 1, 4)?->sql);
        // Just after the delimiter and on the blank line: the statement before.
        $this->assertSame('SELECT 1', SqlSplitter::statementAt($statements, 1, 10)?->sql);
        $this->assertSame('SELECT 1', SqlSplitter::statementAt($statements, 2, 1)?->sql);
        $this->assertSame('SELECT 2', SqlSplitter::statementAt($statements, 3, 1)?->sql);
        $this->assertSame('SELECT 3', SqlSplitter::statementAt($statements, 4, 9)?->sql);
        $this->assertNull(SqlSplitter::statementAt([], 1, 1));
    }

    public function test_leading_words_skip_comments(): void
    {
        $splitter = new SqlSplitter(SqlDialect::for(DatabaseType::PostgreSQL));

        $this->assertSame(['START', 'TRANSACTION'], $splitter->leadingWords("-- c\n/* d */ start transaction isolation level", 2));
        $this->assertSame(['ROLLBACK'], $splitter->leadingWords('rollback;', 3));
        $this->assertSame([], $splitter->leadingWords('(SELECT 1)', 1));
    }
}
