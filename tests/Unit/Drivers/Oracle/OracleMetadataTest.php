<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Data\Database\Metadata\TableReference;
use App\Enums\DatabaseObjectType;
use App\Exceptions\Database\QueryExecutionException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Drivers\OracleDriverWithAnswers;

/**
 * The dictionary queries without a server: what is asked (always bound, never
 * interpolated) and how the answers are read.
 */
final class OracleMetadataTest extends TestCase
{
    /**
     * @param  array<string, list<array<string, mixed>>|QueryExecutionException>  $answers  By a fragment of the SQL.
     */
    private static function driver(array $answers): OracleDriverWithAnswers
    {
        $driver = new OracleDriverWithAnswers;
        $driver->answers = $answers;

        return $driver;
    }

    private static function assertBound(OracleDriverWithAnswers $driver, string ...$names): void
    {
        self::assertNotSame([], $driver->asked);

        foreach ($driver->asked as [$sql, $params]) {
            foreach ($names as $name) {
                self::assertStringNotContainsString("'".$name."'", $sql, 'a name was put into the SQL');
            }
        }

        $bound = array_merge(...array_map(static fn (array $call): array => array_values($call[1]), $driver->asked));

        foreach ($names as $name) {
            self::assertContains($name, $bound);
        }
    }

    public function test_schemas_mark_oracle_maintained_users_as_system(): void
    {
        $driver = self::driver(['all_users' => [['NAME' => 'HR', 'ORACLE_MAINTAINED' => 'N'], ['NAME' => 'SYS', 'ORACLE_MAINTAINED' => 'Y']]]);

        $schemas = $driver->getSchemas('ORCLPDB1');

        $this->assertSame(['HR', 'SYS'], array_map(static fn ($schema): string => $schema->name, $schemas));
        $this->assertFalse($schemas[0]->isSystem);
        $this->assertTrue($schemas[1]->isSystem);
    }

    public function test_tables_views_and_materialized_views(): void
    {
        $driver = self::driver(['all_tables' => [
            ['NAME' => 'EMP', 'KIND' => 'TABLE', 'ROW_ESTIMATE' => '14', 'COMMENTS' => 'Staff'],
            ['NAME' => 'EMP_V', 'KIND' => 'VIEW', 'ROW_ESTIMATE' => null, 'COMMENTS' => null],
            ['NAME' => 'EMP_MV', 'KIND' => 'MATERIALIZED VIEW', 'ROW_ESTIMATE' => null, 'COMMENTS' => null],
        ]]);

        $tables = $driver->getTables('ORCLPDB1', 'HR');

        $this->assertSame([DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::MaterializedView], array_map(static fn ($table) => $table->kind, $tables));
        $this->assertSame(14, $tables[0]->rowEstimate);
        $this->assertSame('Staff', $tables[0]->comment);
        $this->assertSame('HR', $tables[0]->schema);
        $this->assertMatchesRegularExpression("/dropped\s*=\s*'NO'/i", $driver->asked[0][0], 'recycle-bin tables are left out');
        self::assertBound($driver, 'HR');
    }

    public function test_columns_read_types_keys_identity_and_hidden_ones(): void
    {
        $base = ['DATA_LENGTH' => null, 'CHAR_LENGTH' => null, 'CHAR_USED' => null, 'DATA_PRECISION' => null, 'DATA_SCALE' => null, 'NULLABLE' => 'Y', 'DATA_DEFAULT' => null, 'IDENTITY_COLUMN' => 'NO', 'HIDDEN_COLUMN' => 'NO', 'VIRTUAL_COLUMN' => 'NO', 'COMMENTS' => null, 'PK' => null];
        $driver = self::driver(['all_tab_cols' => [
            ['NAME' => 'ID', 'POSITION' => '1', 'DATA_TYPE' => 'NUMBER', 'DATA_PRECISION' => '19', 'DATA_SCALE' => '0', 'NULLABLE' => 'N', 'IDENTITY_COLUMN' => 'YES', 'PK' => 'Y'] + $base,
            ['NAME' => 'NAME', 'POSITION' => '2', 'DATA_TYPE' => 'VARCHAR2', 'DATA_LENGTH' => '80', 'CHAR_LENGTH' => '20', 'CHAR_USED' => 'C', 'DATA_DEFAULT' => "'x' "] + $base,
            ['NAME' => 'PAY', 'POSITION' => '3', 'DATA_TYPE' => 'NUMBER', 'DATA_PRECISION' => '10', 'DATA_SCALE' => '2'] + $base,
            ['NAME' => 'AMOUNT', 'POSITION' => '4', 'DATA_TYPE' => 'NUMBER'] + $base,
            ['NAME' => 'TOTAL', 'POSITION' => '5', 'DATA_TYPE' => 'NUMBER', 'VIRTUAL_COLUMN' => 'YES', 'DATA_DEFAULT' => '"PAY"*12'] + $base,
            ['NAME' => 'SECRET', 'POSITION' => null, 'DATA_TYPE' => 'RAW', 'DATA_LENGTH' => '16', 'HIDDEN_COLUMN' => 'YES'] + $base,
            ['NAME' => 'AT', 'POSITION' => '6', 'DATA_TYPE' => 'TIMESTAMP(6) WITH TIME ZONE'] + $base,
        ]]);

        $columns = $driver->getColumns(new TableReference('EMP', 'HR'));

        $this->assertSame(['NUMBER(19)', 'VARCHAR2(20 CHAR)', 'NUMBER(10,2)', 'NUMBER', 'NUMBER', 'RAW(16)', 'TIMESTAMP(6) WITH TIME ZONE'], array_map(static fn ($column): string => $column->dataType, $columns));
        $this->assertTrue($columns[0]->primaryKey);
        $this->assertTrue($columns[0]->autoIncrement);
        $this->assertFalse($columns[0]->nullable);
        $this->assertSame("'x'", $columns[1]->defaultExpression);
        $this->assertSame(20, $columns[1]->length);
        $this->assertSame('"PAY"*12', $columns[4]->generationExpression);
        $this->assertNull($columns[4]->defaultExpression);
        $this->assertTrue($columns[5]->hidden);
        $this->assertSame(6, $columns[5]->position);
        self::assertBound($driver, 'HR', 'EMP');
    }

    public function test_indexes_group_their_columns_and_skip_lob_indexes(): void
    {
        $driver = self::driver(['all_indexes' => [
            ['NAME' => 'EMP_PK', 'UNIQUENESS' => 'UNIQUE', 'INDEX_TYPE' => 'NORMAL', 'COLUMN_NAME' => 'ID', 'COLUMN_EXPRESSION' => null, 'PK' => 'Y'],
            ['NAME' => 'EMP_NAME_IX', 'UNIQUENESS' => 'NONUNIQUE', 'INDEX_TYPE' => 'FUNCTION-BASED NORMAL', 'COLUMN_NAME' => 'SYS_NC00007$', 'COLUMN_EXPRESSION' => 'UPPER("NAME")', 'PK' => null],
            ['NAME' => 'EMP_U', 'UNIQUENESS' => 'UNIQUE', 'INDEX_TYPE' => 'NORMAL', 'COLUMN_NAME' => 'A', 'COLUMN_EXPRESSION' => null, 'PK' => null],
            ['NAME' => 'EMP_U', 'UNIQUENESS' => 'UNIQUE', 'INDEX_TYPE' => 'NORMAL', 'COLUMN_NAME' => 'B', 'COLUMN_EXPRESSION' => null, 'PK' => null],
            ['NAME' => 'SYS_IL0001$$', 'UNIQUENESS' => 'UNIQUE', 'INDEX_TYPE' => 'LOB', 'COLUMN_NAME' => 'DOC', 'COLUMN_EXPRESSION' => null, 'PK' => null],
        ]]);

        $indexes = $driver->getIndexes(new TableReference('EMP', 'HR'));

        $this->assertSame(['EMP_PK', 'EMP_NAME_IX', 'EMP_U'], array_map(static fn ($index): string => $index->name, $indexes));
        $this->assertTrue($indexes[0]->primary);
        $this->assertSame(['UPPER("NAME")'], $indexes[1]->columns);
        $this->assertSame(['A', 'B'], $indexes[2]->columns);
        $this->assertTrue($indexes[2]->unique);
        self::assertBound($driver, 'HR', 'EMP');
    }

    public function test_foreign_keys(): void
    {
        $driver = self::driver(['all_constraints' => [
            ['NAME' => 'EMP_DEPT_FK', 'COLUMN_NAME' => 'DEPT_ID', 'REF_OWNER' => 'HR', 'REF_TABLE' => 'DEPT', 'REF_COLUMN' => 'ID', 'DELETE_RULE' => 'CASCADE'],
        ]]);

        $keys = $driver->getForeignKeys(new TableReference('EMP', 'HR'));

        $this->assertCount(1, $keys);
        $this->assertSame(['DEPT_ID'], $keys[0]->columns);
        $this->assertSame('DEPT', $keys[0]->referencedTable->name);
        $this->assertSame('HR', $keys[0]->referencedTable->schema);
        $this->assertSame(['ID'], $keys[0]->referencedColumns);
        $this->assertSame('CASCADE', $keys[0]->onDelete);
        self::assertBound($driver, 'HR', 'EMP');
    }

    public function test_routines_flag_invalid_ones_and_triggers_read_their_timing(): void
    {
        $driver = self::driver([
            'all_objects' => [['NAME' => 'RAISE_PAY', 'KIND' => 'PROCEDURE', 'STATUS' => 'VALID'], ['NAME' => 'BROKEN', 'KIND' => 'FUNCTION', 'STATUS' => 'INVALID']],
            'all_triggers' => [['NAME' => 'EMP_BI', 'TABLE_NAME' => 'EMP', 'TRIGGER_TYPE' => 'BEFORE EACH ROW', 'TRIGGERING_EVENT' => 'INSERT OR UPDATE', 'STATUS' => 'DISABLED']],
        ]);

        $routines = $driver->getRoutines('ORCLPDB1', 'HR');
        $this->assertSame([DatabaseObjectType::Procedure, DatabaseObjectType::Function], array_map(static fn ($routine) => $routine->kind, $routines));
        $this->assertNull($routines[0]->comment);
        $this->assertStringContainsString('Invalid', (string) $routines[1]->comment);

        $triggers = $driver->getTriggers('ORCLPDB1', 'HR');
        $this->assertSame('BEFORE', $triggers[0]->timing);
        $this->assertSame(['INSERT', 'UPDATE'], $triggers[0]->events);
        $this->assertFalse($triggers[0]->enabled);
        $this->assertSame('EMP', $triggers[0]->table);
    }

    public function test_definitions_fall_back_to_the_source_when_get_ddl_is_refused(): void
    {
        $driver = self::driver([
            'DBMS_METADATA' => new QueryExecutionException('ORA-31603: object "RAISE_PAY" of type PROCEDURE not found in schema "HR"'),
            'all_source' => [['TEXT' => "PROCEDURE raise_pay AS\n"], ['TEXT' => "BEGIN NULL; END;\n"]],
        ]);

        $this->assertSame("CREATE OR REPLACE PROCEDURE raise_pay AS\nBEGIN NULL; END;", $driver->getRoutineDefinition('ORCLPDB1', 'HR', DatabaseObjectType::Procedure, 'RAISE_PAY'));
        self::assertBound($driver, 'HR', 'RAISE_PAY', 'PROCEDURE');
    }

    public function test_definitions_come_from_get_ddl(): void
    {
        $driver = self::driver(['DBMS_METADATA' => [['DDL' => "\n  CREATE OR REPLACE TRIGGER \"HR\".\"EMP_BI\" BEFORE INSERT ON emp BEGIN NULL; END;\n"]]]);

        $this->assertSame('CREATE OR REPLACE TRIGGER "HR"."EMP_BI" BEFORE INSERT ON emp BEGIN NULL; END;', $driver->getTriggerDefinition('ORCLPDB1', 'HR', 'EMP', 'EMP_BI'));
        self::assertBound($driver, 'HR', 'EMP_BI', 'TRIGGER');
    }
}
