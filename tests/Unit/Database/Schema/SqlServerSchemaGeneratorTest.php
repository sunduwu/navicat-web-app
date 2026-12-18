<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Drivers\SQLServer\SqlServerSchemaGenerator;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use PHPUnit\Framework\TestCase;

class SqlServerSchemaGeneratorTest extends TestCase
{
    use SchemaFixtures;

    private function generator(): SqlServerSchemaGenerator
    {
        return new SqlServerSchemaGenerator(
            static fn (string $identifier): string => '['.str_replace(']', ']]', $identifier).']',
            static fn (string $value): string => "N'".str_replace("'", "''", $value)."'",
        );
    }

    private function current(): TableDefinition
    {
        return self::table('t', [
            self::column('id', 'int', autoIncrement: true),
            self::column('qty', 'int', default: new DefaultValue(DefaultKind::Expression, '0')),
            self::column('label', 'nvarchar(50)', nullable: true, collation: 'Latin1_General_CI_AS'),
            self::column('old', 'int', nullable: true),
        ], ['id'], [
            self::index('ix_t_label', ['label']),
            self::index('uq_t_qty', ['qty'], IndexKind::Unique, constraint: true),
        ], [], new TableOptions, 'dbo');
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     * @param  array<string, string>  $defaults  Live default constraint names, by column.
     */
    private function plan(callable $edit, array $defaults = ['qty' => 'DF__t__qty__5EBF139D']): SchemaChangePlan
    {
        $current = $this->current();

        return $this->generator()->plan($current, TableDefinition::fromArray($edit($current->toArray()), $current->table), [], $defaults);
    }

    public function test_a_new_column_gets_a_named_default_constraint(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][] = ['name' => 'status', 'originalName' => null, 'type' => 'nvarchar(10)', 'nullable' => false, 'default' => ['kind' => 'literal', 'value' => "it's new"]];

            return $d;
        });

        $this->assertSame(["ALTER TABLE [dbo].[t] ADD [status] nvarchar(10) NOT NULL CONSTRAINT [DF_t_status] DEFAULT N'it''s new'"], $plan->statements);
        $this->assertTrue($plan->atomic);
    }

    public function test_a_type_change_drops_and_re_adds_the_default_by_its_real_name(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][1]['type'] = 'bigint';

            return $d;
        });

        $this->assertSame([
            'ALTER TABLE [dbo].[t] DROP CONSTRAINT [uq_t_qty]',
            'ALTER TABLE [dbo].[t] DROP CONSTRAINT [DF__t__qty__5EBF139D]',
            'ALTER TABLE [dbo].[t] ALTER COLUMN [qty] bigint NOT NULL',
            'ALTER TABLE [dbo].[t] ADD CONSTRAINT [DF_t_qty] DEFAULT 0 FOR [qty]',
            'ALTER TABLE [dbo].[t] ADD CONSTRAINT [uq_t_qty] UNIQUE ([qty])',
        ], $plan->statements, 'The unique key on the column is dropped first and made again after.');
        $this->assertContains('type_conversion', array_map(static fn ($w): string => $w->code, $plan->warnings));
    }

    public function test_nullability_restates_the_type_and_keeps_the_collation(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][2]['nullable'] = false;

            return $d;
        });

        $this->assertSame([
            'DROP INDEX [ix_t_label] ON [dbo].[t]',
            'ALTER TABLE [dbo].[t] ALTER COLUMN [label] nvarchar(50) COLLATE Latin1_General_CI_AS NOT NULL',
            'CREATE INDEX [ix_t_label] ON [dbo].[t] ([label])',
        ], $plan->statements);
    }

    public function test_a_default_change_alone_replaces_the_constraint(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][1]['default'] = ['kind' => 'expression', 'value' => '1'];
            $d['columns'][3]['default'] = ['kind' => 'expression', 'value' => 'getdate()'];

            return $d;
        });

        $this->assertSame([
            'ALTER TABLE [dbo].[t] DROP CONSTRAINT [DF__t__qty__5EBF139D]',
            'ALTER TABLE [dbo].[t] ADD CONSTRAINT [DF_t_qty] DEFAULT 1 FOR [qty]',
            'ALTER TABLE [dbo].[t] ADD CONSTRAINT [DF_t_old] DEFAULT getdate() FOR [old]',
        ], $plan->statements);
    }

    public function test_columns_are_renamed_with_sp_rename(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][3]['name'] = "n]e'w";

            return $d;
        });

        $this->assertSame(["EXEC sp_rename N'[dbo].[t].[old]', N'n]e''w', N'COLUMN'"], $plan->statements);
    }

    public function test_the_identity_of_an_existing_column_cannot_change(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('SQL Server cannot change the identity of an existing column.');

        $this->plan(function (array $d): array {
            $d['columns'][3]['autoIncrement'] = true;

            return $d;
        });
    }

    public function test_a_dropped_column_loses_its_default_constraint_first(): void
    {
        $plan = $this->plan(function (array $d): array {
            array_splice($d['columns'], 1, 1);
            $d['indexes'] = [$d['indexes'][0]];

            return $d;
        });

        $this->assertSame([
            'ALTER TABLE [dbo].[t] DROP CONSTRAINT [uq_t_qty]',
            'ALTER TABLE [dbo].[t] DROP CONSTRAINT [DF__t__qty__5EBF139D]',
            'ALTER TABLE [dbo].[t] DROP COLUMN [qty]',
        ], $plan->statements);
        $this->assertTrue($plan->destructive());
    }

    public function test_a_new_table_with_identity_keys_defaults_and_indexes(): void
    {
        $desired = self::table('n', [
            self::column('id', 'int', originalName: null, autoIncrement: true),
            self::column('code', 'varchar(20)', originalName: null, default: new DefaultValue(DefaultKind::Literal, 'x')),
            self::column('at', 'datetime2(3)', originalName: null, nullable: true, default: new DefaultValue(DefaultKind::Expression, 'SYSDATETIME()')),
        ], ['id'], [
            self::index('uq_n_code', ['code'], IndexKind::Unique, originalName: null),
            self::index('ix_n_at', ['at'], originalName: null),
        ], [self::foreignKey('fk_n_t', ['id'], 't', ['id'], originalName: null)], new TableOptions(comment: 'New table'), 'dbo');

        $this->assertSame([
            "CREATE TABLE [dbo].[n] (\n  [id] int NOT NULL IDENTITY(1,1),\n  [code] varchar(20) NOT NULL CONSTRAINT [DF_n_code] DEFAULT N'x',\n  [at] datetime2(3) NULL CONSTRAINT [DF_n_at] DEFAULT sysdatetime(),\n  CONSTRAINT [PK_n] PRIMARY KEY ([id]),\n  CONSTRAINT [uq_n_code] UNIQUE ([code]),\n  CONSTRAINT [fk_n_t] FOREIGN KEY ([id]) REFERENCES [dbo].[t] ([id]) ON DELETE CASCADE\n)",
            'CREATE INDEX [ix_n_at] ON [dbo].[n] ([at])',
            "EXEC sp_addextendedproperty N'MS_Description', N'New table', N'SCHEMA', N'dbo', N'TABLE', N'n'",
        ], $this->generator()->plan(null, $desired)->statements);
    }

    public function test_indexes_and_tables_are_renamed_with_sp_rename_and_actions_are_planned(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['indexes'][0]['name'] = 'ix_t_label2';
            $d['indexes'][1]['name'] = 'uq_t_qty2';

            return $d;
        });

        $this->assertSame([
            "EXEC sp_rename N'[dbo].[t].[ix_t_label]', N'ix_t_label2', N'INDEX'",
            "EXEC sp_rename N'[dbo].[uq_t_qty]', N'uq_t_qty2', N'OBJECT'",
        ], $plan->statements);

        $table = new TableReference('t', 'dbo', 'db');
        $this->assertSame(["EXEC sp_rename N'[dbo].[t]', N't2', N'OBJECT'"], $this->generator()->action($table, TableAction::Rename, 't2', false)->statements);
        $this->assertSame(['TRUNCATE TABLE [dbo].[t]'], $this->generator()->action($table, TableAction::Truncate, null, false)->statements);
        $this->assertSame(['DROP TABLE [dbo].[t]'], $this->generator()->action($table, TableAction::Drop, null, false)->statements);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->generator()->action($table, TableAction::Truncate, null, true);
    }

    public function test_only_sql_server_rules_and_expressions_are_accepted(): void
    {
        $this->assertSame(['NO ACTION', 'CASCADE', 'SET NULL', 'SET DEFAULT'], $this->generator()->referentialActions());
        $this->assertTrue($this->generator()->isAllowedExpression('getdate()'));
        $this->assertTrue($this->generator()->isAllowedExpression('NEWID()'));
        $this->assertFalse($this->generator()->isAllowedExpression('now()'));

        $this->expectException(SchemaChangeRejectedException::class);
        $this->plan(function (array $d): array {
            $d['columns'][3]['default'] = ['kind' => 'expression', 'value' => '(SELECT 1)'];

            return $d;
        });
    }
}
