<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Drivers\SQLite\SqliteStatementGuard;
use App\Exceptions\Database\QueryExecutionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqliteStatementGuardTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'attach' => ["ATTACH DATABASE 'x.db' AS x"],
            'attach lowercase, no DATABASE keyword' => ["attach 'x.db' as x"],
            'attach after a comment' => ["/* hi */ -- there\n  ATTACH 'x.db' AS x"],
            'attach with odd whitespace' => ["\tATTACH\n'x.db'AS x"],
            'vacuum into' => ["VACUUM INTO '/var/www/public/x.php'"],
            'vacuum schema into' => ["vacuum main into 'x.db'"],
            'explain vacuum into' => ["EXPLAIN VACUUM INTO 'x.db'"],
            'batch' => ['SELECT 1; DELETE FROM t'],
            'batch after a trigger body' => ['CREATE TRIGGER t AFTER INSERT ON a BEGIN DELETE FROM b; END; DROP TABLE a'],
            'batch hidden after a string' => ["SELECT 'a;b'; DROP TABLE t"],
            'batch after an unterminated-looking backslash' => ["SELECT 'a\\'; ATTACH 'x' AS y"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowed(): array
    {
        return [
            'select' => ['SELECT * FROM t'],
            'trailing semicolon and comment' => ["SELECT 1;  -- done\n;"],
            'keyword inside a string' => ["SELECT 'ATTACH DATABASE x; VACUUM INTO y'"],
            'keyword inside a quoted identifier' => ['SELECT "attach", `vacuum`, [into] FROM t'],
            'keyword inside comments' => ["SELECT 1 /* ATTACH 'x' AS y; */ -- ; VACUUM INTO 'z'"],
            'escaped quote' => ["SELECT 'it''s; ATTACH'"],
            'insert into' => ["INSERT INTO vacuum_log (note) VALUES ('ok')"],
            'plain vacuum' => ['VACUUM'],
            'trigger body with several statements' => ['CREATE TRIGGER t AFTER INSERT ON a BEGIN UPDATE a SET x = CASE WHEN 1 THEN 2 END; DELETE FROM b; END'],
            'detach' => ['DETACH DATABASE x'],
            'semicolon in an unterminated block comment' => ['SELECT 1 /* ; ATTACH'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refuses(string $sql): void
    {
        $this->expectException(QueryExecutionException::class);

        SqliteStatementGuard::assertAllowed($sql);
    }

    #[DataProvider('allowed')]
    public function test_allows(string $sql): void
    {
        SqliteStatementGuard::assertAllowed($sql);

        $this->addToAssertionCount(1);
    }
}
