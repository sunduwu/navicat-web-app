<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Drivers\PostgreSQL\PostgreSqlSchemaGenerator;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use PHPUnit\Framework\TestCase;

class PostgreSqlSchemaGeneratorTest extends TestCase
{
    use SchemaFixtures;

    private function generator(int $version = 160000): PostgreSqlSchemaGenerator
    {
        return new PostgreSqlSchemaGenerator(
            static fn (string $identifier): string => '"'.str_replace('"', '""', $identifier).'"',
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $version,
        );
    }

    private function current(): TableDefinition
    {
        return self::table('t', [
            self::column('id', 'integer', autoIncrement: true),
            self::column('code', 'text'),
            self::column('serial_id', 'integer', autoIncrement: true, default: new DefaultValue(DefaultKind::Preserved, "nextval('t_serial_id_seq'::regclass)")),
            self::column('note', 'character varying(50)', nullable: true),
        ], ['id'], [
            self::index('t_code_key', ['code'], IndexKind::Unique, constraint: true),
            self::index('t_note_idx', ['note'], IndexKind::Unique),
        ], [], new TableOptions, 'public');
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     * @param  list<ReferencingForeignKey>  $referencing
     */
    private function plan(callable $edit, int $version = 160000, array $referencing = []): SchemaChangePlan
    {
        $current = $this->current();

        return $this->generator($version)->plan($current, TableDefinition::fromArray($edit($current->toArray()), $current->table), $referencing);
    }

    /**
     * @param  list<string>  $codes
     */
    private function assertWarnings(SchemaChangePlan $plan, array $codes): void
    {
        $this->assertSame($codes, array_map(static fn ($w): string => $w->code, $plan->warnings));
    }

    public function test_type_change_uses_using_cast_and_warns(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][1]['type'] = 'integer';

            return $d;
        });

        $this->assertSame(['ALTER TABLE "public"."t" ALTER COLUMN "code" TYPE integer USING "code"::integer'], $plan->statements);
        $this->assertTrue($plan->atomic);
        $this->assertWarnings($plan, ['type_family', 'type_conversion']);
    }

    public function test_type_change_within_a_family_relies_on_the_implicit_conversion(): void
    {
        // An explicit ::varchar(10) cast silently truncates; the implicit assignment
        // conversion raises "value too long", so the whole change rolls back instead.
        $plan = $this->plan(function (array $d): array {
            $d['columns'][3]['type'] = 'varchar(10)';

            return $d;
        });

        $this->assertSame(['ALTER TABLE "public"."t" ALTER COLUMN "note" TYPE varchar(10)'], $plan->statements);
        $this->assertWarnings($plan, ['narrow_type', 'type_conversion']);
    }

    public function test_rename_then_retype_uses_the_new_name(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][3]['name'] = 'remark';
            $d['columns'][3]['type'] = 'text';
            $d['columns'][3]['nullable'] = false;
            $d['columns'][3]['default'] = ['kind' => 'literal', 'value' => "it's"];
            $d['columns'][3]['comment'] = 'Free text';
            $d['indexes'][1]['columns'] = ['remark'];

            return $d;
        });

        $this->assertSame([
            'ALTER TABLE "public"."t" RENAME COLUMN "note" TO "remark"',
            'ALTER TABLE "public"."t" ALTER COLUMN "remark" TYPE text',
            'ALTER TABLE "public"."t" ALTER COLUMN "remark" SET NOT NULL',
            'ALTER TABLE "public"."t" ALTER COLUMN "remark" SET DEFAULT \'it\'\'s\'',
            'COMMENT ON COLUMN "public"."t"."remark" IS \'Free text\'',
        ], $plan->statements);
    }

    public function test_new_unique_is_a_constraint_and_existing_unique_index_drops_as_index(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['indexes'][0]['columns'] = ['code', 'note'];
            $d['indexes'][1] = self::index('t_note_uniq', ['note'], IndexKind::Unique, originalName: null)->toArray();

            return $d;
        });

        $this->assertSame([
            'ALTER TABLE "public"."t" DROP CONSTRAINT "t_code_key"',
            'DROP INDEX "public"."t_note_idx"',
            'ALTER TABLE "public"."t" ADD CONSTRAINT "t_code_key" UNIQUE ("code", "note")',
            'ALTER TABLE "public"."t" ADD CONSTRAINT "t_note_uniq" UNIQUE ("note")',
        ], $plan->statements);
    }

    public function test_plain_index_with_method(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['indexes'][] = (new IndexDefinition('t_code_gin', null, ['code'], IndexKind::Index, 'gin'))->toArray();

            return $d;
        });

        $this->assertSame(['CREATE INDEX "t_code_gin" ON "public"."t" USING gin ("code")'], $plan->statements);
    }

    public function test_dropping_unique_constraint_referenced_by_fk_is_refused_naming_fk(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('orders.orders_code_fk');

        $this->plan(function (array $d): array {
            $d['indexes'] = [$d['indexes'][1]];

            return $d;
        }, referencing: [new ReferencingForeignKey('orders_code_fk', new TableReference('orders', 'public', 'db'), ['code'])]);
    }

    public function test_dropping_the_primary_key_referenced_by_fk_is_refused(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('orders_t_fk');

        $this->plan(function (array $d): array {
            $d['primaryKey'] = [];

            return $d;
        }, referencing: [new ReferencingForeignKey('orders_t_fk', new TableReference('orders', 'public', 'db'), ['id'])]);
    }

    public function test_identity_toggle_on_pg10_and_refused_on_pg96(): void
    {
        $on = $this->plan(function (array $d): array {
            $d['columns'][1]['type'] = 'text';
            $d['columns'][1]['autoIncrement'] = true;

            return $d;
        }, 100000);
        $this->assertSame(['ALTER TABLE "public"."t" ALTER COLUMN "code" ADD GENERATED BY DEFAULT AS IDENTITY'], $on->statements);

        $off = $this->plan(function (array $d): array {
            $d['columns'][0]['autoIncrement'] = false;

            return $d;
        }, 100000);
        $this->assertSame(['ALTER TABLE "public"."t" ALTER COLUMN "id" DROP IDENTITY IF EXISTS'], $off->statements);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('PostgreSQL 10');
        $this->plan(function (array $d): array {
            $d['columns'][1]['autoIncrement'] = true;

            return $d;
        }, 90600);
    }

    public function test_serial_ai_off_drops_default_and_warns_sequence_kept(): void
    {
        $plan = $this->plan(function (array $d): array {
            $d['columns'][2]['autoIncrement'] = false;

            return $d;
        });

        $this->assertSame(['ALTER TABLE "public"."t" ALTER COLUMN "serial_id" DROP DEFAULT'], $plan->statements);
        $this->assertWarnings($plan, ['sequence_kept']);
    }

    public function test_reorder_is_unsupported(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('PostgreSQL cannot reorder columns.');

        $this->plan(function (array $d): array {
            [$d['columns'][1], $d['columns'][3]] = [$d['columns'][3], $d['columns'][1]];

            return $d;
        });
    }

    public function test_double_quotes_in_identifiers_are_doubled(): void
    {
        $current = self::table('q"t', [self::column('a"b', 'integer')], schema: 's"x');
        $desired = self::table('q"t2', [self::column('c"d', 'integer', originalName: 'a"b')], schema: 's"x');

        $this->assertSame([
            'ALTER TABLE "s""x"."q""t" RENAME COLUMN "a""b" TO "c""d"',
            'ALTER TABLE "s""x"."q""t" RENAME TO "q""t2"',
        ], $this->generator()->plan($current, $desired)->statements);
    }

    public function test_create_table_with_comments_emits_comment_on_statements(): void
    {
        $desired = self::table('items', [
            self::column('id', 'bigint', originalName: null, autoIncrement: true),
            self::column('sku', 'varchar(32)', originalName: null, comment: 'Stock unit'),
            self::column('created', 'timestamp with time zone', originalName: null, default: new DefaultValue(DefaultKind::Expression, 'now()')),
            self::column('owner', 'integer', originalName: null, nullable: true),
            self::column('tags', 'text[]', originalName: null, nullable: true),
        ], ['id'], [
            self::index('items_sku_key', ['sku'], IndexKind::Unique, originalName: null),
            self::index('items_owner_idx', ['owner'], originalName: null),
        ], [self::foreignKey('items_owner_fk', ['owner'], 'users', ['id'], originalName: null, referencedSchema: 'public')], new TableOptions('Items'), 'public');

        $plan = $this->generator()->plan(null, $desired);

        $this->assertSame([
            implode("\n", [
                'CREATE TABLE "public"."items" (',
                '  "id" bigint NOT NULL GENERATED BY DEFAULT AS IDENTITY,',
                '  "sku" varchar(32) NOT NULL,',
                '  "created" timestamp with time zone NOT NULL DEFAULT now(),',
                '  "owner" integer NULL,',
                '  "tags" text[] NULL,',
                '  PRIMARY KEY ("id"),',
                '  CONSTRAINT "items_sku_key" UNIQUE ("sku"),',
                '  CONSTRAINT "items_owner_fk" FOREIGN KEY ("owner") REFERENCES "public"."users" ("id") ON DELETE CASCADE',
                ')',
            ]),
            'CREATE INDEX "items_owner_idx" ON "public"."items" ("owner")',
            'COMMENT ON TABLE "public"."items" IS \'Items\'',
            'COMMENT ON COLUMN "public"."items"."sku" IS \'Stock unit\'',
        ], $plan->statements);
        $this->assertTrue($plan->atomic);
    }

    public function test_key_and_identity_columns_are_not_null_even_when_marked_nullable(): void
    {
        // The designer's new columns allow NULL; PostgreSQL refuses NULL on an identity
        // or primary key column ("conflicting NULL/NOT NULL declarations").
        $desired = self::table('items', [
            self::column('id', 'integer', originalName: null, nullable: true, autoIncrement: true),
            self::column('code', 'text', originalName: null, nullable: true),
            self::column('label', 'text', originalName: null, nullable: true),
        ], ['id', 'code'], [], [], new TableOptions, 'public');

        $this->assertSame([implode("\n", [
            'CREATE TABLE "public"."items" (',
            '  "id" integer NOT NULL GENERATED BY DEFAULT AS IDENTITY,',
            '  "code" text NOT NULL,',
            '  "label" text NULL,',
            '  PRIMARY KEY ("id", "code")',
            ')',
        ])], $this->generator()->plan(null, $desired)->statements);

        // Nor does a nullable key column in a save of an existing table plan a change.
        $plan = $this->plan(function (array $data): array {
            $data['columns'][0]['nullable'] = true;

            return $data;
        });
        $this->assertSame([], $plan->statements);
    }

    public function test_mysql_only_options_are_refused(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);

        $this->plan(function (array $d): array {
            $d['options']['engine'] = 'InnoDB';

            return $d;
        });
    }

    public function test_gen_random_uuid_needs_pg13(): void
    {
        $edit = function (array $d): array {
            $d['columns'][1]['default'] = ['kind' => 'expression', 'value' => 'gen_random_uuid()'];

            return $d;
        };

        $this->assertSame(['ALTER TABLE "public"."t" ALTER COLUMN "code" SET DEFAULT gen_random_uuid()'], $this->plan($edit)->statements);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->plan($edit, 120000);
    }

    public function test_actions(): void
    {
        $table = new TableReference('t', 'public', 'db');

        $this->assertSame(['ALTER TABLE "public"."t" RENAME TO "u"'], $this->generator()->action($table, TableAction::Rename, 'u', false)->statements);
        $this->assertSame(['TRUNCATE TABLE "public"."t" CASCADE'], $this->generator()->action($table, TableAction::Truncate, null, true)->statements);
        $this->assertSame(['TRUNCATE TABLE "public"."t"'], $this->generator()->action($table, TableAction::Truncate, null, false)->statements);
        $this->assertSame(['DROP TABLE "public"."t"'], $this->generator()->action($table, TableAction::Drop, null, false)->statements);
    }
}
