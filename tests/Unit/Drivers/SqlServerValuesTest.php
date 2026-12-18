<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\SQLServer\SqlServerValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlServerValuesTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string|null, string|null, string|null}>
     */
    public static function values(): array
    {
        $latin = 'Latin1_General_CI_AS';

        return [
            'é fits CP1252' => ['café', 'varchar(10)', $latin, 'CP1252', null],
            'kanji does not fit CP1252' => ['漢字', 'varchar(10)', $latin, 'CP1252', '“漢字” cannot be stored in a column with collation Latin1_General_CI_AS.'],
            'kanji fits CP932' => ['漢字', 'char(4)', 'Japanese_CI_AS', 'CP932', null],
            'text columns are checked too' => ['€ ok, 漢 not', 'text', $latin, 'CP1252', '“€ ok, 漢 not” cannot be stored in a column with collation Latin1_General_CI_AS.'],
            'nvarchar takes anything' => ['漢字', 'nvarchar(10)', $latin, null, null],
            'UTF-8 collations take anything' => ['漢字', 'varchar(10)', 'Latin1_General_100_CI_AS_SC_UTF8', null, null],
            'datetime .000' => ['2024-02-29 13:05:00.000', 'datetime', null, null, null],
            'datetime .003' => ['2024-02-29 13:05:00.003', 'datetime', null, null, null],
            'datetime .007' => ['2024-02-29T13:05:00.007', 'datetime', null, null, null],
            'datetime without fraction' => ['2024-02-29 13:05:00', 'datetime', null, null, null],
            'datetime date only' => ['2024-02-29', 'datetime', null, null, null],
            'datetime trailing zeros' => ['2024-02-29 13:05:00.0030000', 'datetime', null, null, null],
            'datetime .001 is rounded' => ['2024-02-29 13:05:00.001', 'datetime', null, null, '“2024-02-29 13:05:00.001” would be rounded by a datetime column.'],
            'datetime .0031 is rounded' => ['2024-02-29 13:05:00.0031', 'datetime', null, null, '“2024-02-29 13:05:00.0031” would be rounded by a datetime column.'],
            'datetime2 keeps .001' => ['2024-02-29 13:05:00.001', 'datetime2(3)', null, null, null],
            'smalldatetime minutes' => ['2024-02-29 13:05', 'smalldatetime', null, null, null],
            'smalldatetime :00' => ['2024-02-29 13:05:00', 'smalldatetime', null, null, null],
            'smalldatetime seconds are rounded' => ['2024-02-29 13:05:30', 'smalldatetime', null, null, '“2024-02-29 13:05:30” would be rounded by a smalldatetime column.'],
            'money 4 places' => ['2.2500', 'money', null, null, null],
            'money trailing zeros' => ['-1.234500', 'money', null, null, null],
            'money 5 places' => ['1.23456', 'money', null, null, '“1.23456” has more than 4 decimal places: a money column would round it.'],
            'smallmoney 5 places' => ['0.00001', 'smallmoney', null, null, '“0.00001” has more than 4 decimal places: a smallmoney column would round it.'],
            'not a date: the server answers' => ['tomorrow', 'datetime', null, null, null],
        ];
    }

    #[DataProvider('values')]
    public function test_values_the_server_would_change_are_refused(string $value, string $type, ?string $collation, ?string $codePage, ?string $expected): void
    {
        $this->assertSame($expected, SqlServerValues::check($value, $type, $collation, $codePage));
    }
}
