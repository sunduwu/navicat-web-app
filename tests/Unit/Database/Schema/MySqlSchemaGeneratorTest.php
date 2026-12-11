<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Drivers\MySQL\MySqlSchemaGenerator;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use PHPUnit\Framework\TestCase;

class MySqlSchemaGeneratorTest extends TestCase
{
    use SchemaFixtures;

    private function generator(bool $isMariaDb = false, string $version = '8.0.36'): MySqlSchemaGenerator
    {
        return new MySqlSchemaGenerator(
            static fn (string $identifier): string => '`'.str_replace('`', '``', $identifier).'`',
            static fn (string $value): string => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'",
            $isMariaDb,
            $version,
        );
    }

    private function current(): TableDefinition
    {
        return self::table('t', [
            self::column('id', 'int(11)', autoIncrement: true),
            self::column('email', 'varchar(100)'),
            self::column('updated_at', 'timestamp', nullable: true, default: new DefaultValue(DefaultKind::Expression, 'CURRENT_TIMESTAMP'), onUpdate: 'current_timestamp()'),
            self::column('name', 'varchar(50)', nullable: true, collation: 'utf8mb4_bin', charset: 'utf8mb4'),
        ], ['id'], [self::index('t_email', ['email'], IndexKind::Unique)]);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     */
    private function plan(callable $edit, bool $isMariaDb = false, string $version = '8.0.36'): SchemaChangePlan
    {
        $current = $this->current();

        return $this->generator($isMariaDb, $version)->plan($current, TableDefinition::fromArray($edit($current->toArray()), $current->table));
    }

    public function test_rename_and_widen_is_one_change_clause(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][1]['name'] = 'email_address';
            $d['columns'][1]['type'] = 'varchar(255)';
            $d['indexes'][0]['columns'] = ['email_address'];

            return $d;
        });

        $this->assertSame(['ALTER TABLE `db`.`t` CHANGE COLUMN `email` `email_address` varchar(255) NOT NULL'], $plan->statements);
        $this->assertTrue($plan->atomic);
    }

    public function test_change_restates_charset_collation_and_on_update(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][2]['comment'] = 'Last change';
            $d['columns'][3]['name'] = 'full_name';

            return $d;
        });

        $sql = $plan->statements[0];
        $this->assertStringContainsString("CHANGE COLUMN `updated_at` `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'Last change'", $sql);
        $this->assertStringContainsString('CHANGE COLUMN `name` `full_name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL', $sql);
    }

    public function test_identifiers_with_backticks_are_doubled(): void
    {
        $current = self::table('we`ird', [self::column('a`b')]);
        $desired = self::table('we`ird', [self::column('c`d', originalName: 'a`b')]);

        $plan = $this->generator()->plan($current, $desired);

        $this->assertSame(['ALTER TABLE `db`.`we``ird` CHANGE COLUMN `a``b` `c``d` int NOT NULL'], $plan->statements);
    }

    public function test_clause_order(): void
    {
        $current = self::table('t', [
            self::column('id'),
            self::column('old', nullable: true),
            self::column('ref', nullable: true),
            self::column('renamed', 'varchar(10)', nullable: true),
        ], ['id'], [self::index('i_old', ['old']), self::index('i_ren', ['ref'])], [self::foreignKey('fk_old', ['ref'], 'o', ['id'])], new TableOptions('x'));

        $desired = self::table('t', [
            self::column('id'),
            self::column('ref', nullable: true),
            self::column('renamed', 'varchar(20)', nullable: true),
            self::column('added', originalName: null, nullable: true),
        ], ['id', 'ref'], [self::index('i_new', ['added']), self::index('i_renamed', ['ref'], originalName: 'i_ren')], [self::foreignKey('fk_new', ['added'], 'o', ['id'], originalName: null)], new TableOptions('y'));

        $sql = $this->generator()->plan($current, $desired)->statements[0];
        $positions = array_map(static fn (string $needle): int|false => strpos($sql, $needle), [
            'DROP FOREIGN KEY `fk_old`',
            'DROP INDEX `i_old`',
            'DROP PRIMARY KEY',
            'DROP COLUMN `old`',
            'CHANGE COLUMN `renamed`',
            'ADD COLUMN `added`',
            'ADD PRIMARY KEY (`id`, `ref`)',
            'ADD INDEX `i_new` (`added`)',
            'RENAME INDEX `i_ren` TO `i_renamed`',
            'ADD CONSTRAINT `fk_new` FOREIGN KEY (`added`) REFERENCES `db`.`o` (`id`) ON DELETE CASCADE',
            "COMMENT='y'",
        ]);

        $this->assertNotContains(false, $positions, $sql);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, $sql);
    }

    public function test_table_rename_is_last_and_plan_is_not_atomic_with_warning(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['name'] = 'people';
            $d['columns'][1]['type'] = 'varchar(200)';

            return $d;
        });

        $this->assertCount(2, $plan->statements);
        $this->assertSame('RENAME TABLE `db`.`t` TO `db`.`people`', $plan->statements[1]);
        $this->assertFalse($plan->atomic);
        $this->assertContains('non_atomic', array_map(static fn ($w): string => $w->code, $plan->warnings));
    }

    public function test_rename_only_is_atomic(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['name'] = 'people';

            return $d;
        });

        $this->assertSame(['RENAME TABLE `db`.`t` TO `db`.`people`'], $plan->statements);
        $this->assertTrue($plan->atomic);
    }

    public function test_key_and_auto_increment_columns_are_not_null(): void
    {
        $desired = self::table('items', [
            self::column('id', 'int', originalName: null, nullable: true, autoIncrement: true),
            self::column('label', 'text', originalName: null, nullable: true),
        ], ['id'], [], [], new TableOptions);

        $this->assertStringContainsString('`id` int NOT NULL AUTO_INCREMENT,', $this->generator()->plan(null, $desired)->statements[0]);
        $this->assertStringContainsString('`label` text NULL', $this->generator()->plan(null, $desired)->statements[0]);
    }

    public function test_create_table_with_pk_indexes_fk_and_options(): void
    {
        $desired = self::table('items', [
            self::column('id', 'bigint unsigned', originalName: null, autoIncrement: true),
            self::column('sku', 'varchar(32)', originalName: null),
            self::column('price', 'decimal(10,2)', originalName: null, default: new DefaultValue(DefaultKind::Literal, '0.00')),
            self::column('owner_id', 'bigint unsigned', originalName: null, nullable: true, comment: "Owner's id"),
        ], ['id'], [self::index('items_sku', ['sku'], IndexKind::Unique, originalName: null)], [self::foreignKey('items_owner', ['owner_id'], 'users', ['id'], originalName: null)], new TableOptions('Items', 'InnoDB', 'utf8mb4', 'utf8mb4_unicode_ci'));

        $plan = $this->generator()->plan(null, $desired);

        $this->assertSame([implode("\n", [
            'CREATE TABLE `db`.`items` (',
            '  `id` bigint unsigned NOT NULL AUTO_INCREMENT,',
            '  `sku` varchar(32) NOT NULL,',
            "  `price` decimal(10,2) NOT NULL DEFAULT '0.00',",
            "  `owner_id` bigint unsigned NULL COMMENT 'Owner\\'s id',",
            '  PRIMARY KEY (`id`),',
            '  UNIQUE INDEX `items_sku` (`sku`),',
            '  CONSTRAINT `items_owner` FOREIGN KEY (`owner_id`) REFERENCES `db`.`users` (`id`) ON DELETE CASCADE',
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Items'",
        ])], $plan->statements);
        $this->assertTrue($plan->atomic);
        $this->assertSame([], $plan->warnings);
    }

    public function test_expression_default_outside_allowlist_is_rejected(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('not an allowed default expression');

        $this->plan(function (array $d): array {
            $d['columns'][1]['default'] = ['kind' => 'expression', 'value' => 'SLEEP(10)'];

            return $d;
        });
    }

    public function test_allowed_expression_defaults(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][2]['default'] = ['kind' => 'expression', 'value' => 'current_timestamp(3)'];
            $d['columns'][2]['type'] = 'timestamp(3)';
            $d['columns'][2]['onUpdate'] = null;

            return $d;
        });

        $this->assertStringContainsString('timestamp(3) NULL DEFAULT CURRENT_TIMESTAMP(3)', $plan->statements[0]);
    }

    public function test_enum_type_with_quote_escape_passes_grammar(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][1]['type'] = "enum('a','it''s')";

            return $d;
        });

        $this->assertStringContainsString("CHANGE COLUMN `email` `email` enum('a','it''s') NOT NULL", $plan->statements[0]);
    }

    public function test_invalid_changed_type_is_rejected(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('invalid type');

        $this->plan(function (array $d): array {
            $d['columns'][1]['type'] = "enum('a\\', 'b') ; DROP TABLE x";

            return $d;
        });
    }

    public function test_rename_index_falls_back_on_mariadb_10_1(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['indexes'][0]['name'] = 't_email_unique';

            return $d;
        }, true, '10.1.48-MariaDB');

        $this->assertSame(['ALTER TABLE `db`.`t` DROP INDEX `t_email`, ADD UNIQUE INDEX `t_email_unique` (`email`)'], array_map(
            static fn (string $sql): string => (string) preg_replace('/\s*\n\s*/', ' ', $sql),
            $plan->statements,
        ));
    }

    public function test_rename_index_on_mysql_8(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['indexes'][0]['name'] = 't_email_unique';

            return $d;
        });

        $this->assertSame(['ALTER TABLE `db`.`t` RENAME INDEX `t_email` TO `t_email_unique`'], $plan->statements);
    }

    public function test_recreating_a_foreign_key_with_the_same_name_runs_in_two_statements(): void
    {
        $current = self::table('t', [self::column('id'), self::column('a')], ['id'], [], [self::foreignKey('fk', ['a'], 'o', ['id'])]);
        $desired = self::table('t', [self::column('id'), self::column('a')], ['id'], [], [self::foreignKey('fk', ['a'], 'p', ['id'])]);

        $plan = $this->generator()->plan($current, $desired);

        $this->assertSame('ALTER TABLE `db`.`t` DROP FOREIGN KEY `fk`', $plan->statements[0]);
        $this->assertStringContainsString('ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `db`.`p`', $plan->statements[1]);
        $this->assertFalse($plan->atomic);
    }

    public function test_reordering_restates_columns_with_positions(): void
    {
        $plan = $this->plan(function (array $d): array {
            [$d['columns'][1], $d['columns'][3]] = [$d['columns'][3], $d['columns'][1]];

            return $d;
        });

        $sql = $plan->statements[0];
        $this->assertStringContainsString('CHANGE COLUMN `id` `id` int(11) NOT NULL AUTO_INCREMENT FIRST', $sql);
        $this->assertStringContainsString('CHANGE COLUMN `name` `name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER `id`', $sql);
        $this->assertStringContainsString('CHANGE COLUMN `email` `email` varchar(100) NOT NULL AFTER `updated_at`', $sql);
    }

    public function test_invalid_referential_action_and_option_tokens_are_rejected(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);

        $this->plan(function (array $d): array {
            $d['options']['engine'] = 'InnoDB; DROP TABLE x';

            return $d;
        });
    }

    public function test_no_changes_is_an_empty_plan(): void
    {
        $this->assertTrue($this->plan(static fn (array $d): array => $d)->isEmpty());
    }

    public function test_actions(): void
    {
        $table = new TableReference('t', null, 'db');

        $this->assertSame(['RENAME TABLE `db`.`t` TO `db`.`u`'], $this->generator()->action($table, TableAction::Rename, 'u', false)->statements);
        $this->assertSame(['TRUNCATE TABLE `db`.`t`'], $this->generator()->action($table, TableAction::Truncate, null, false)->statements);
        $this->assertSame(['DROP TABLE `db`.`t`'], $this->generator()->action($table, TableAction::Drop, null, false)->statements);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('MySQL cannot truncate with cascade.');
        $this->generator()->action($table, TableAction::Truncate, null, true);
    }

    public function test_charset_and_collation_are_left_out_for_non_text_types(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][3]['type'] = 'int';

            return $d;
        });

        $this->assertStringContainsString('CHANGE COLUMN `name` `name` int NULL', $plan->statements[0]);
        $this->assertStringNotContainsString('CHARACTER SET', $plan->statements[0]);
    }
}
