<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Data\Database\Records\DataColumn;
use App\Drivers\Oracle\OracleValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OracleValuesTest extends TestCase
{
    public function test_dates_are_written_with_the_session_masks(): void
    {
        $this->assertSame("TO_DATE(:p, 'YYYY-MM-DD HH24:MI:SS')", OracleValues::writeExpression('DATE', ':p'));
        $this->assertSame("TO_TIMESTAMP(:p, 'YYYY-MM-DD HH24:MI:SS.FF6')", OracleValues::writeExpression('TIMESTAMP(6)', ':p'));
        $this->assertSame("TO_TIMESTAMP_TZ(:p, 'YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM')", OracleValues::writeExpression('TIMESTAMP(6) WITH TIME ZONE', ':p'));
        $this->assertSame("TO_TIMESTAMP(:p, 'YYYY-MM-DD HH24:MI:SS.FF6')", OracleValues::writeExpression('TIMESTAMP(6) WITH LOCAL TIME ZONE', ':p'));
        $this->assertSame(':p', OracleValues::writeExpression('VARCHAR2(20)', ':p'));
        $this->assertSame('?', OracleValues::writeExpression('NUMBER(10,2)', '?'));
    }

    public function test_the_session_settings_use_the_same_masks(): void
    {
        foreach (["NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'", "NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF6'", "NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM'", "NLS_NUMERIC_CHARACTERS = '.,'"] as $setting) {
            $this->assertStringContainsString($setting, OracleValues::SESSION_NLS);
        }

        $this->assertStringStartsWith('ALTER SESSION SET ', OracleValues::SESSION_NLS);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readOnlyTypes(): iterable
    {
        foreach (['LONG', 'LONG RAW', 'BFILE', 'XMLTYPE', 'SYS.XMLTYPE', 'SDO_GEOMETRY', 'MDSYS.SDO_GEOMETRY', 'ROWID', 'UROWID', 'INTERVAL DAY(2) TO SECOND(6)', 'INTERVAL YEAR(2) TO MONTH', 'MDSYS.X', 'HR.ADDRESS_T'] as $type) {
            yield $type => [$type];
        }
    }

    #[DataProvider('readOnlyTypes')]
    public function test_unsupported_types_are_read_only(string $type): void
    {
        $this->assertNotNull(OracleValues::readOnlyReason($type, false));
    }

    public function test_ordinary_types_are_writable(): void
    {
        foreach (['NUMBER(10)', 'NUMBER', 'FLOAT(126)', 'BINARY_DOUBLE', 'VARCHAR2(5)', 'NVARCHAR2(5)', 'CHAR(1)', 'CLOB', 'NCLOB', 'BLOB', 'RAW(16)', 'DATE', 'TIMESTAMP(6)', 'TIMESTAMP(6) WITH TIME ZONE'] as $type) {
            $this->assertNull(OracleValues::readOnlyReason($type, false), $type);
        }

        $this->assertSame('identity', OracleValues::readOnlyReason('NUMBER', true));
    }

    private static function column(string $type, bool $nullable): DataColumn
    {
        return new DataColumn('NOTE', $type, $nullable, null, false, false, false, false);
    }

    public function test_empty_string_is_flagged(): void
    {
        $this->assertSame('Oracle stores an empty string as NULL.', OracleValues::emptyStringProblem(self::column('VARCHAR2(20)', true), ''));
        $this->assertSame('Oracle stores an empty string as NULL.', OracleValues::emptyStringProblem(self::column('VARCHAR2(20)', false), ''));
        $this->assertSame('Oracle stores an empty string as NULL.', OracleValues::emptyStringProblem(self::column('CLOB', true), ''));
        $this->assertNull(OracleValues::emptyStringProblem(self::column('VARCHAR2(20)', true), 'a'));
        $this->assertNull(OracleValues::emptyStringProblem(self::column('VARCHAR2(20)', true), ' '));
    }

    public function test_literals(): void
    {
        $this->assertSame("'O''Brien'", OracleValues::literal("O'Brien"));
        $this->assertSame('NULL', OracleValues::literal(null));
        $this->assertSame('1', OracleValues::literal(true));
        $this->assertSame('0', OracleValues::literal(false));
        $this->assertSame('42', OracleValues::literal(42));
        $this->assertSame('1.5', OracleValues::literal(1.5));
    }
}
