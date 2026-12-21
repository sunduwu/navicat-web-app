<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Drivers\Oracle\OracleStatementKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OracleStatementKindTest extends TestCase
{
    private const REFUSAL = 'Read-only mode runs SELECT statements only on Oracle.';

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        foreach ([
            '/* x */ DROP TABLE t', 'BEGIN NULL; END;', 'DECLARE x NUMBER; BEGIN NULL; END;', 'CALL p()', 'EXEC p', 'EXECUTE p',
            'LOCK TABLE t IN EXCLUSIVE MODE', 'ALTER SESSION SET x = 1', 'COMMIT', 'ROLLBACK', 'SAVEPOINT a', 'SET TRANSACTION READ WRITE', 'GRANT SELECT ON t TO u',
            'UPDATE t SET a = 1', 'MERGE INTO t USING s ON (1 = 1) WHEN MATCHED THEN UPDATE SET a = 1', 'CREATE TABLE t (a NUMBER)',
            'INSERT INTO t VALUES (1)', 'DELETE FROM t',
            'WITH FUNCTION f RETURN NUMBER IS BEGIN RETURN 1; END; SELECT f FROM dual', 'with /* x */ procedure p IS BEGIN NULL; END; SELECT 1 FROM dual', 'TRUNCATE TABLE t', 'PURGE RECYCLEBIN', 'FLASHBACK TABLE t TO BEFORE DROP', '-- only a comment', '(SELECT 1 FROM dual)',
        ] as $sql) {
            yield $sql => [$sql];
        }
    }

    #[DataProvider('refused')]
    public function test_everything_but_select_and_with_is_refused_in_read_only_mode(string $sql): void
    {
        $this->assertSame(self::REFUSAL, OracleStatementKind::readOnlyRefusal($sql));
    }

    public function test_only_select_and_with_pass_the_read_only_guard(): void
    {
        foreach (['SELECT 1 FROM dual', "-- c\nSELECT 1 FROM dual", '/* a */ select * from t', 'WITH x AS (SELECT 1 a FROM dual) SELECT a FROM x'] as $sql) {
            $this->assertNull(OracleStatementKind::readOnlyRefusal($sql), $sql);
        }
    }

    public function test_statement_kinds(): void
    {
        $expected = [
            'UPDATE t SET a = 1' => 'dml', 'insert into t values (1)' => 'dml', 'DELETE FROM t' => 'dml', 'MERGE INTO t USING s ON (1=1) WHEN MATCHED THEN UPDATE SET a = 1' => 'dml',
            'CREATE TABLE t (a NUMBER)' => 'ddl', 'ALTER TABLE t ADD b NUMBER' => 'ddl', 'DROP TABLE t' => 'ddl', 'TRUNCATE TABLE t' => 'ddl', 'RENAME a TO b' => 'ddl',
            'GRANT SELECT ON t TO u' => 'ddl', 'REVOKE SELECT ON t FROM u' => 'ddl', "COMMENT ON TABLE t IS 'x'" => 'ddl',
            'BEGIN NULL; END;' => 'plsql', 'DECLARE n NUMBER; BEGIN NULL; END;' => 'plsql', 'CALL p()' => 'plsql',
            'COMMIT' => 'transaction', 'ROLLBACK' => 'transaction', 'SAVEPOINT a' => 'transaction', 'SET TRANSACTION READ ONLY' => 'transaction',
            'SELECT 1 FROM dual' => 'select', 'WITH x AS (SELECT 1 FROM dual) SELECT * FROM x' => 'select',
            'ALTER SESSION SET NLS_LANGUAGE = x' => 'other', 'LOCK TABLE t IN SHARE MODE' => 'dml',
        ];

        foreach ($expected as $sql => $kind) {
            $this->assertSame($kind, OracleStatementKind::of($sql), $sql);
        }
    }

    public function test_the_pl_sql_unit_a_create_statement_makes(): void
    {
        $this->assertSame(['type' => 'PROCEDURE', 'schema' => null, 'name' => 'P'], OracleStatementKind::createdUnit('CREATE OR REPLACE PROCEDURE p AS BEGIN NULL; END;'));
        $this->assertSame(['type' => 'PACKAGE BODY', 'schema' => 'HR', 'name' => 'PK'], OracleStatementKind::createdUnit('create or replace editionable package body hr.pk as end;'));
        $this->assertSame(['type' => 'TRIGGER', 'schema' => 'HR', 'name' => 'My Trg'], OracleStatementKind::createdUnit('CREATE TRIGGER "HR"."My Trg" BEFORE INSERT ON t BEGIN NULL; END;'));
        $this->assertSame(['type' => 'TYPE', 'schema' => null, 'name' => 'ADDR_T'], OracleStatementKind::createdUnit('CREATE TYPE addr_t AS OBJECT (a NUMBER)'));
        $this->assertNull(OracleStatementKind::createdUnit('CREATE TABLE t (a NUMBER)'));
        $this->assertNull(OracleStatementKind::createdUnit('BEGIN NULL; END;'));
    }
}
