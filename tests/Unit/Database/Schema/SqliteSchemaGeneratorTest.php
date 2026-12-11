<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Drivers\SQLite\SqliteSchemaGenerator;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use PHPUnit\Framework\TestCase;

class SqliteSchemaGeneratorTest extends TestCase
{
    use SchemaFixtures;

    private function generator(string $version = '3.45.1'): SqliteSchemaGenerator
    {
        return new SqliteSchemaGenerator(
            static fn (string $identifier): string => '"'.str_replace('"', '""', $identifier).'"',
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $version,
        );
    }

    private function current(?string $originalSql = null): TableDefinition
    {
        return self::table('t', [
            self::column('id', 'INTEGER', autoIncrement: true),
            self::column('name', 'TEXT', nullable: true),
            self::column('qty', 'INTEGER', default: new DefaultValue(DefaultKind::Literal, '0')),
        ], ['id'], [self::index('t_name', ['name'])], database: 'main', originalSql: $originalSql ?? 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" TEXT, "qty" INTEGER NOT NULL DEFAULT \'0\')');
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     * @param  list<string>  $triggers
     * @param  list<ReferencingForeignKey>  $referencing
     */
    private function plan(callable $edit, ?string $originalSql = null, array $triggers = [], string $version = '3.45.1', array $referencing = []): SchemaChangePlan
    {
        $current = $this->current($originalSql);

        return $this->generator($version)->plan($current, TableDefinition::fromArray($edit($current->toArray()), $current->table), $triggers, $referencing);
    }

    public function test_add_and_rename_columns_use_alter_without_rebuild(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][1]['name'] = 'label';
            $d['indexes'][0]['columns'] = ['label'];
            $d['columns'][] = self::column('note', 'TEXT', originalName: null, nullable: true)->toArray();
            $d['indexes'][] = self::index('t_qty', ['qty'], IndexKind::Unique, originalName: null)->toArray();

            return $d;
        });

        $this->assertFalse($plan->rebuild);
        $this->assertTrue($plan->atomic);
        $this->assertSame([
            'ALTER TABLE "main"."t" RENAME COLUMN "name" TO "label"',
            'ALTER TABLE "main"."t" ADD COLUMN "note" TEXT NULL',
            'CREATE UNIQUE INDEX "main"."t_qty" ON "t" ("qty")',
        ], $plan->statements);
    }

    public function test_drop_column_without_dependents_uses_alter(): void
    {
        $plan = $this->plan(function (array $d): array {
            unset($d['columns'][2]);
            $d['columns'] = array_values($d['columns']);

            return $d;
        });

        $this->assertSame(['ALTER TABLE "main"."t" DROP COLUMN "qty"'], $plan->statements);
    }

    public function test_drop_column_needs_a_rebuild_before_sqlite_3_35(): void
    {
        $plan = $this->plan(function (array $d): array {
            unset($d['columns'][2]);
            $d['columns'] = array_values($d['columns']);

            return $d;
        }, version: '3.31.1');

        $this->assertTrue($plan->rebuild);
    }

    public function test_type_change_rebuilds_and_copies_shared_columns(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['name'] = 'items';
            $d['columns'][1]['name'] = 'label';
            $d['columns'][1]['type'] = 'VARCHAR(40)';
            $d['indexes'][0]['columns'] = ['label'];
            unset($d['columns'][2]);
            $d['columns'] = array_values($d['columns']);
            $d['columns'][] = self::column('added', 'REAL', originalName: null, default: new DefaultValue(DefaultKind::Expression, '1.5'))->toArray();

            return $d;
        });

        $this->assertTrue($plan->rebuild);
        $this->assertTrue($plan->atomic);
        $this->assertSame([
            'PRAGMA foreign_keys=OFF',
            'PRAGMA legacy_alter_table=ON',
            implode("\n", [
                'CREATE TABLE "main"."__dbstudio_new_t" (',
                '  "id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,',
                '  "label" VARCHAR(40) NULL,',
                '  "added" REAL NOT NULL DEFAULT 1.5',
                ')',
            ]),
            'INSERT INTO "main"."__dbstudio_new_t" ("id", "label") SELECT "id", "name" FROM "main"."t"',
            'DROP TABLE "main"."t"',
            'ALTER TABLE "main"."__dbstudio_new_t" RENAME TO "items"',
            'CREATE INDEX "main"."t_name" ON "items" ("label")',
            'PRAGMA "main".foreign_key_check("items")',
            'PRAGMA legacy_alter_table=OFF',
            'PRAGMA foreign_keys=ON',
        ], $plan->statements);
        $this->assertContains('rebuild', array_map(static fn ($w): string => $w->code, $plan->warnings));
        $this->assertTrue(SqliteSchemaGenerator::runsOutsideTransaction('PRAGMA foreign_keys=OFF'));
        $this->assertFalse(SqliteSchemaGenerator::runsOutsideTransaction('PRAGMA "main".foreign_key_check("items")'));
    }

    public function test_rebuild_recreates_indexes_and_triggers(): void
    {
        $trigger = 'CREATE TRIGGER "t_touch" AFTER UPDATE ON "t" BEGIN SELECT 1; END';
        $plan = $this->plan(function (array $d): array {
            $d['columns'][2]['type'] = 'REAL';
            $d['foreignKeys'][] = self::foreignKey('t_parent', ['qty'], 'parents', ['id'], originalName: null)->toArray();

            return $d;
        }, triggers: [$trigger]);

        $this->assertContains('CREATE INDEX "main"."t_name" ON "t" ("name")', $plan->statements);
        $this->assertContains($trigger, $plan->statements);
        $this->assertStringContainsString('CONSTRAINT "t_parent" FOREIGN KEY ("qty") REFERENCES "parents" ("id") ON DELETE CASCADE', $plan->statements[2]);
        $this->assertLessThan(array_search('PRAGMA "main".foreign_key_check("t")', $plan->statements, true), array_search($trigger, $plan->statements, true));
    }

    public function test_rebuild_with_triggers_refuses_renames(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('trigger');

        $this->plan(function (array $d): array {
            $d['columns'][2]['type'] = 'REAL';
            $d['columns'][2]['name'] = 'amount';

            return $d;
        }, triggers: ['CREATE TRIGGER "x" AFTER UPDATE ON "t" BEGIN SELECT 1; END']);
    }

    public function test_rebuild_refused_for_check_constraint_and_without_rowid(): void
    {
        try {
            $this->plan(function (array $d): array {
                $d['columns'][2]['type'] = 'REAL';

                return $d;
            }, 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY, "name" TEXT, "qty" INTEGER CHECK (qty >= 0)) WITHOUT ROWID');
            $this->fail('Expected the rebuild to be refused.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('rebuild_refused', $exception->errorCode());
            $this->assertStringContainsString('CHECK constraints', $exception->getMessage());
            $this->assertStringContainsString('WITHOUT ROWID', $exception->getMessage());
        }
    }

    public function test_keywords_inside_quoted_names_do_not_refuse_a_rebuild(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][2]['type'] = 'REAL';

            return $d;
        }, 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" TEXT DEFAULT \'check this\', "qty" INTEGER NOT NULL DEFAULT \'0\')');

        $this->assertTrue($plan->rebuild);
    }

    public function test_drop_column_in_index_needs_rebuild(): void
    {
        $plan = $this->plan(function (array $d): array {
            unset($d['columns'][1]);
            $d['columns'] = array_values($d['columns']);
            $d['indexes'] = [];

            return $d;
        });

        $this->assertTrue($plan->rebuild);
        $this->assertContains('INSERT INTO "main"."__dbstudio_new_t" ("id", "qty") SELECT "id", "qty" FROM "main"."t"', $plan->statements);
    }

    public function test_quotes_in_identifiers(): void
    {
        $current = self::table('q"t', [self::column('a"b', 'TEXT')], database: 'main', originalSql: 'CREATE TABLE "q""t" ("a""b" TEXT NOT NULL)');
        $desired = self::table('q"t', [self::column('c"d', 'TEXT', originalName: 'a"b')], database: 'main');

        $this->assertSame(['ALTER TABLE "main"."q""t" RENAME COLUMN "a""b" TO "c""d"'], $this->generator()->plan($current, $desired)->statements);
    }

    public function test_create_table(): void
    {
        $desired = self::table('items', [
            self::column('id', 'INTEGER', originalName: null),
            self::column('sku', 'TEXT', originalName: null, collation: 'NOCASE'),
            self::column('parent', 'INTEGER', originalName: null, nullable: true),
        ], ['id'], [self::index('items_sku', ['sku'], IndexKind::Unique, originalName: null)], [self::foreignKey('items_parent', ['parent'], 'items', ['id'], originalName: null)], database: 'main');

        $this->assertSame([
            implode("\n", [
                'CREATE TABLE "main"."items" (',
                '  "id" INTEGER NOT NULL,',
                '  "sku" TEXT COLLATE NOCASE NOT NULL,',
                '  "parent" INTEGER NULL,',
                '  PRIMARY KEY ("id"),',
                '  CONSTRAINT "items_parent" FOREIGN KEY ("parent") REFERENCES "items" ("id") ON DELETE CASCADE',
                ')',
            ]),
            'CREATE UNIQUE INDEX "main"."items_sku" ON "items" ("sku")',
        ], $this->generator()->plan(null, $desired)->statements);
    }

    public function test_auto_increment_needs_a_single_integer_primary_key(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('INTEGER PRIMARY KEY');

        $this->generator()->plan(null, self::table('x', [self::column('id', 'TEXT', originalName: null, autoIncrement: true)], ['id'], database: 'main'));
    }

    public function test_comments_and_options_are_refused(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('SQLite');

        $this->plan(function (array $d): array {
            $d['columns'][1]['comment'] = 'Label';

            return $d;
        });
    }

    public function test_actions(): void
    {
        $table = new TableReference('t', null, 'main');

        $this->assertSame(['ALTER TABLE "main"."t" RENAME TO "u"'], $this->generator()->action($table, TableAction::Rename, 'u', false)->statements);
        $this->assertSame(['DELETE FROM "main"."t"'], $this->generator()->action($table, TableAction::Truncate, null, false)->statements);
        $this->assertSame(['DROP TABLE "main"."t"'], $this->generator()->action($table, TableAction::Drop, null, false)->statements);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->generator()->action($table, TableAction::Truncate, null, true);
    }

    public function test_rebuild_refused_when_collations_or_conflict_clauses_would_be_lost(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('column collations');

        $this->plan(function (array $d): array {
            $d['columns'][2]['type'] = 'REAL';

            return $d;
        }, 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" TEXT COLLATE NOCASE, "qty" INTEGER NOT NULL DEFAULT \'0\')');
    }

    public function test_rebuild_refused_when_it_would_break_incoming_foreign_keys(): void
    {
        // The rebuild runs with legacy_alter_table=ON, so references in other tables are
        // not rewritten: renaming the table, or a referenced column, would break them.
        $referencing = [new ReferencingForeignKey('fk_orders_0', new TableReference('orders', null, 'main'), ['id'])];
        $retype = static function (array $d): array {
            $d['columns'][2]['type'] = 'REAL';

            return $d;
        };

        foreach ([
            'table rename' => static function (array $d) use ($retype): array {
                $d['name'] = 'clients';

                return $retype($d);
            },
            'referenced column rename' => static function (array $d) use ($retype): array {
                $d['columns'][0]['name'] = 'cid';
                $d['primaryKey'] = ['cid'];

                return $retype($d);
            },
        ] as $case => $edit) {
            try {
                $this->plan($edit, referencing: $referencing);
                $this->fail("Expected the {$case} rebuild to be refused.");
            } catch (SchemaChangeRejectedException $exception) {
                $this->assertSame('rebuild_refused', $exception->errorCode(), $case);
                $this->assertStringContainsString('orders.fk_orders_0', $exception->getMessage(), $case);
            }
        }

        // A rebuild that keeps the referenced names is fine.
        $this->assertTrue($this->plan($retype, referencing: $referencing)->rebuild);
        // So is a table rename without a rebuild (SQLite rewrites the references itself).
        $this->assertFalse($this->plan(static function (array $d): array {
            $d['name'] = 'clients';

            return $d;
        }, referencing: $referencing)->rebuild);
    }
}
