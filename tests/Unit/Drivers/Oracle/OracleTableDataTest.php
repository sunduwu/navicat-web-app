<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\RowChange;
use App\Enums\FilterOperator;
use App\Enums\RowChangeType;
use App\Enums\SortDirection;
use App\Exceptions\Database\QueryExecutionException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Drivers\OracleDriverWithAnswers;

/**
 * The data tab's SQL on Oracle, as the base driver builds it with the Oracle pieces.
 */
final class OracleTableDataTest extends TestCase
{
    private static function driver(): OracleDriverRunningNothing
    {
        $driver = new OracleDriverRunningNothing;
        $base = ['DATA_LENGTH' => null, 'CHAR_LENGTH' => null, 'CHAR_USED' => null, 'DATA_PRECISION' => null, 'DATA_SCALE' => null, 'NULLABLE' => 'Y', 'DATA_DEFAULT' => null, 'IDENTITY_COLUMN' => 'NO', 'HIDDEN_COLUMN' => 'NO', 'VIRTUAL_COLUMN' => 'NO', 'COMMENTS' => null, 'PK' => null];
        $driver->answers = ['all_tab_cols' => [
            ['NAME' => 'ID', 'POSITION' => '1', 'DATA_TYPE' => 'NUMBER', 'PK' => 'Y'] + $base,
            ['NAME' => 'NAME', 'POSITION' => '2', 'DATA_TYPE' => 'VARCHAR2', 'CHAR_LENGTH' => '20'] + $base,
            ['NAME' => 'DOC', 'POSITION' => '3', 'DATA_TYPE' => 'CLOB'] + $base,
            ['NAME' => 'SHAPE', 'POSITION' => '4', 'DATA_TYPE' => 'SDO_GEOMETRY'] + $base,
            ['NAME' => 'BORN', 'POSITION' => '5', 'DATA_TYPE' => 'DATE'] + $base,
        ]];

        return $driver;
    }

    public function test_a_sorted_page_with_a_search(): void
    {
        $driver = self::driver();
        $driver->getTableData(new TableReference('EMP', 'HR'), new TableDataRequest(page: 3, perPage: 20, orderBy: [new SortClause('NAME', SortDirection::Descending)], search: '50%'));

        [$sql, $bindings] = $driver->ran[0];
        $this->assertSame(
            'SELECT "ID", "NAME", "DOC", CASE WHEN "SHAPE" IS NULL THEN NULL ELSE \'(SDO_GEOMETRY value not shown)\' END AS "SHAPE", "BORN" FROM "HR"."EMP"'
            ." WHERE (UPPER(TO_CHAR(\"ID\")) LIKE UPPER(?) ESCAPE '!' OR UPPER(TO_CHAR(\"NAME\")) LIKE UPPER(?) ESCAPE '!'"
            ." OR UPPER(TO_CHAR(DBMS_LOB.SUBSTR(\"DOC\", 1000, 1))) LIKE UPPER(?) ESCAPE '!' OR UPPER(TO_CHAR(NULL)) LIKE UPPER(?) ESCAPE '!'"
            ." OR UPPER(TO_CHAR(\"BORN\")) LIKE UPPER(?) ESCAPE '!')"
            .' ORDER BY "NAME" DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY',
            $sql,
        );
        $this->assertSame(['%50!%%', '%50!%%', '%50!%%', '%50!%%', '%50!%%', 40, 21], $bindings);
    }

    public function test_empty_filters_look_for_null(): void
    {
        $driver = self::driver();
        $driver->getTableData(new TableReference('EMP', 'HR'), new TableDataRequest(filter: new RowFilter([
            new FilterCondition('NAME', FilterOperator::IsEmpty),
            new FilterCondition('DOC', FilterOperator::IsNotEmpty),
        ])));

        $this->assertStringContainsString('WHERE (TO_CHAR("NAME") IS NULL AND TO_CHAR(DBMS_LOB.SUBSTR("DOC", 1000, 1)) IS NOT NULL) OFFSET', $driver->ran[0][0]);
    }

    public function test_dates_are_written_through_the_session_mask(): void
    {
        $statement = self::driver()->rowChangeStatement(new TableReference('EMP', 'HR'), new RowChange(RowChangeType::Update, ['ID' => 7], ['BORN' => '2024-02-03 10:00:00', 'NAME' => 'x']));

        $this->assertSame('UPDATE "HR"."EMP" SET "BORN" = TO_DATE(?, \'YYYY-MM-DD HH24:MI:SS\'), "NAME" = ? WHERE "ID" = ?', $statement->sql);
    }

    public function test_a_row_of_defaults_only_is_refused(): void
    {
        $this->expectException(QueryExecutionException::class);
        $this->expectExceptionMessage('Oracle needs at least one value to insert a row.');

        self::driver()->rowChangeStatement(new TableReference('EMP', 'HR'), new RowChange(RowChangeType::Insert));
    }
}

class OracleDriverRunningNothing extends OracleDriverWithAnswers
{
    /** @var list<array{string, array<int|string, mixed>}> */
    public array $ran = [];

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $this->ran[] = [$sql, $bindings];

        return new QueryResult([], [], 0.0);
    }
}
