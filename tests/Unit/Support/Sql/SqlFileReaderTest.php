<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Sql;

use App\Enums\DatabaseType;
use App\Exceptions\Import\ImportFailedException;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlFileReader;
use App\Support\Sql\SqlSplitter;
use App\Support\Sql\SqlStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlFileReaderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{DatabaseType, string}>
     */
    public static function scripts(): array
    {
        return [
            'postgres quotes and comments' => [DatabaseType::PostgreSQL, "-- lead\n  SELECT '😀é'; SELECT 2\r\n;\nSELECT\n 3;\nSELECT 'a;''b'; SELECT E'a\\';b';\n"
                ."DO \$\$ BEGIN RAISE NOTICE 'x;'; END \$\$; SELECT \$fn\$ a \$\$ ; b \$fn\$;\nSELECT /* a /* ; */ ; */ 1; PREPARE p AS SELECT \$1;\n"
                ."CREATE OR REPLACE FUNCTION f() RETURNS int LANGUAGE sql BEGIN ATOMIC SELECT 1; SELECT 2; END;\nBEGIN; UPDATE t SET a = 1; ROLLBACK;\nSELECT 'unterminated; x"],
            'mysql delimiter and bodies' => [DatabaseType::MySQL, "/*!40101 SET NAMES utf8 */;\n/* plain */;\nSELECT 'it\\'s; ok'; SELECT `a;b` FROM t # c;d\n;\n"
                ."DELIMITER \$\$\nCREATE PROCEDURE p()\nBEGIN\n  SELECT 1;\nEND\$\$\nDELIMITER ;\nCALL p();\n"
                ."CREATE DEFINER=`root`@`localhost` PROCEDURE q(IN n INT)\nlbl: BEGIN\n  DECLARE i INT DEFAULT 0;\n"
                ."  IF n > 0 THEN SET i = CASE WHEN n > 1 THEN 2 ELSE 1 END; END IF;\n  WHILE i < n DO SET i = i + 1; END WHILE;\nEND;\n"
                ."CREATE TRIGGER trg BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; SET NEW.b = 2; END;\nDELIMITER //\nSELECT 1//\nSELECT 2"],
            'mariadb anonymous block' => [DatabaseType::MariaDB, "BEGIN NOT ATOMIC DECLARE x INT; SET x = 1; SELECT x; END; SELECT 2;\nSELECT \"a;\\\"b\";"],
            'sql server batches' => [DatabaseType::SQLServer, "SET NOCOUNT ON;\nGO\nCREATE PROCEDURE p AS\nBEGIN\n  SELECT 'x\nGO\n'; SELECT 2;\nEND\ngo 2\n/* GO\n*/ EXEC p\r\nGO\r\nSELECT [GO] FROM t\nGO"],
            'sqlite trigger' => [DatabaseType::SQLite, "CREATE TEMP TRIGGER trg AFTER INSERT ON t BEGIN\n  UPDATE t SET a = CASE WHEN new.a IS NULL THEN 0 ELSE new.a END;\n  DELETE FROM u;\nEND;\nSELECT [a;b] FROM t; SELECT 1"],
        ];
    }

    #[DataProvider('scripts')]
    public function test_every_buffer_size_gives_the_statements_of_split(DatabaseType $type, string $script): void
    {
        $expected = self::describe((new SqlSplitter(SqlDialect::for($type)))->split($script));
        $path = $this->file($script);

        for ($block = 1; $block <= strlen($script) + 1; $block++) {
            $reader = new SqlFileReader($path, SqlDialect::for($type), $block);
            $this->assertSame($expected, self::describe([...$reader->statements()]), "block of {$block} bytes");
            $this->assertSame(strlen($script), $reader->bytesRead());
        }
    }

    public function test_split_part_returns_only_complete_statements(): void
    {
        $splitter = new SqlSplitter(SqlDialect::for(DatabaseType::MySQL));

        $part = $splitter->splitPart("SELECT 1; SELECT 2;\nDELIMITER \$\$\nSELECT 3\$\$ SELECT", ';');
        $this->assertSame(['SELECT 1', 'SELECT 2', 'SELECT 3'], array_map(static fn (SqlStatement $statement): string => $statement->sql, $part['statements']));
        $this->assertSame('$$', $part['delimiter']);
        $this->assertSame(strlen("SELECT 1; SELECT 2;\nDELIMITER \$\$\nSELECT 3\$\$"), $part['consumed']);

        // A DELIMITER line counts only once its line end is there.
        $part = $splitter->splitPart("SELECT 1;\nDELIMITER \$", ';');
        $this->assertSame(';', $part['delimiter']);
        $this->assertSame(strlen('SELECT 1;'), $part['consumed']);
    }

    public function test_a_byte_order_mark_is_skipped(): void
    {
        $reader = new SqlFileReader($this->file("\xEF\xBB\xBFSELECT 1;"), SqlDialect::for(DatabaseType::PostgreSQL));

        $this->assertSame([['SELECT 1', 1, 1, 1, 9]], self::describe([...$reader->statements()]));
    }

    public function test_a_16_mb_statement_is_refused(): void
    {
        $path = $this->file('SELECT 1; SELECT \''.str_repeat('x', 16 * 1024 * 1024).'\';');
        $reader = new SqlFileReader($path, SqlDialect::for(DatabaseType::PostgreSQL));
        $seen = [];

        try {
            foreach ($reader->statements() as $statement) {
                $seen[] = $statement->sql;
            }

            $this->fail('A statement over 16 MB was read.');
        } catch (ImportFailedException $exception) {
            $this->assertSame('statement_too_large', $exception->errorCode);
            $this->assertStringContainsString('line 1', $exception->getMessage());
        }

        $this->assertSame(['SELECT 1'], $seen);
    }

    public function test_memory_stays_flat_on_a_large_file(): void
    {
        $path = $this->file('');
        $file = fopen($path, 'wb');
        $this->assertNotFalse($file);
        $line = "INSERT INTO t VALUES (1, 'some text; with a delimiter', 'more text');\n";

        for ($i = 0; $i < 100000; $i++) {
            fwrite($file, $line);
        }

        fclose($file);
        $before = memory_get_usage();
        $peak = 0;
        $count = 0;

        foreach ((new SqlFileReader($path, SqlDialect::for(DatabaseType::MySQL)))->statements() as $statement) {
            $count++;
            $peak = max($peak, memory_get_usage() - $before);
        }

        $this->assertSame(100000, $count);
        $this->assertLessThan(4 * 1024 * 1024, $peak, 'about 7 MB of SQL');
    }

    /**
     * @param  list<SqlStatement>  $statements
     * @return list<array{string, int, int, int, int}>
     */
    private static function describe(array $statements): array
    {
        return array_map(static fn (SqlStatement $statement): array => [$statement->sql, $statement->startLine, $statement->startColumn, $statement->endLine, $statement->endColumn], $statements);
    }

    private function file(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sqlr');
        file_put_contents($path, $content);
        $this->paths[] = $path;

        return $path;
    }
}
