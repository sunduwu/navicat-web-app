<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Schema\TableChanges;
use App\Services\Database\Schema\TableDiff;
use App\Services\Database\Schema\WarningRules;
use PHPUnit\Framework\TestCase;

class TableDiffTest extends TestCase
{
    use SchemaFixtures;

    private function current(): TableDefinition
    {
        return self::table(
            'users',
            [
                self::column('id'),
                self::column('email', 'varchar(100)'),
                self::column('name', 'varchar(50)', nullable: true),
                self::column('team_id', 'int', nullable: true),
            ],
            ['id'],
            [self::index('users_email', ['email'], IndexKind::Unique), self::index('users_name', ['name'])],
            [self::foreignKey('users_team', ['team_id'], 'teams', ['id'])],
        );
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     */
    private function desired(callable $edit): TableDefinition
    {
        $current = $this->current();

        return TableDefinition::fromArray($edit($current->toArray()), $current->table);
    }

    private function compare(TableDefinition $desired): TableChanges
    {
        return (new TableDiff)->compare($this->current(), $desired);
    }

    private function assertRejected(TableDefinition $desired, string $reason, string $message): void
    {
        try {
            $this->compare($desired);
            $this->fail('Expected the change to be rejected.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame($reason, $exception->errorCode());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * @return list<SchemaWarning>
     */
    private function warnings(TableDefinition $desired): array
    {
        return WarningRules::for($this->compare($desired), WarningRules::genericFamily(...));
    }

    /**
     * @param  list<SchemaWarning>  $warnings
     */
    private function warning(array $warnings, string $code): SchemaWarning
    {
        foreach ($warnings as $warning) {
            if ($warning->code === $code) {
                $this->addToAssertionCount(1);

                return $warning;
            }
        }

        $this->fail(sprintf('No "%s" warning among: %s', $code, implode(', ', array_map(static fn (SchemaWarning $w): string => $w->code, $warnings))));
    }

    public function test_no_changes_is_empty(): void
    {
        $changes = $this->compare($this->current());

        $this->assertTrue($changes->isEmpty());
        $this->assertFalse($changes->create);
    }

    public function test_create_when_current_is_null(): void
    {
        $desired = $this->current();

        $changes = (new TableDiff)->compare(null, $desired);

        $this->assertTrue($changes->create);
        $this->assertCount(4, $changes->addedColumns);
        $this->assertCount(2, $changes->addedIndexes);
        $this->assertCount(1, $changes->addedForeignKeys);
        $this->assertSame(['from' => [], 'to' => ['id']], $changes->primaryKey);
    }

    public function test_rename_is_detected_by_original_name_not_drop_add(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['columns'][2]['name'] = 'full_name';
            $d['indexes'][1]['columns'] = ['full_name'];

            return $d;
        }));

        $this->assertSame([], $changes->addedColumns);
        $this->assertSame([], $changes->droppedColumns);
        $this->assertCount(1, $changes->changedColumns);
        $this->assertSame('name', $changes->changedColumns[0]['from']->name);
        $this->assertSame('full_name', $changes->changedColumns[0]['to']->name);
        $this->assertSame(['name' => 'full_name'], $changes->columnRenames);
        // The index on the renamed column follows it: nothing to do.
        $this->assertSame([], $changes->droppedIndexes);
        $this->assertSame([], $changes->addedIndexes);
    }

    public function test_rename_and_retype_is_one_changed_pair(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['columns'][1]['name'] = 'email_address';
            $d['columns'][1]['type'] = 'varchar(255)';
            $d['indexes'][0]['columns'] = ['email_address'];

            return $d;
        }));

        $this->assertCount(1, $changes->changedColumns);
        $this->assertSame('varchar(100)', $changes->changedColumns[0]['from']->type);
        $this->assertSame('varchar(255)', $changes->changedColumns[0]['to']->type);
        $this->assertSame('email_address', $changes->changedColumns[0]['to']->name);
        $this->assertSame([], $changes->addedColumns);
        $this->assertSame([], $changes->droppedColumns);
    }

    public function test_swapping_two_column_names_is_a_rename_conflict(): void
    {
        $this->assertRejected($this->desired(function (array $d): array {
            $d['columns'][1]['name'] = 'name';
            $d['columns'][2]['name'] = 'email';
            $d['indexes'] = [];

            return $d;
        }), 'rename_conflict', 'Save the renames in two steps');
    }

    public function test_renaming_onto_a_dropped_columns_name_is_a_rename_conflict(): void
    {
        $this->assertRejected($this->desired(function (array $d): array {
            unset($d['columns'][2]);
            $d['columns'] = array_values($d['columns']);
            $d['columns'][1]['name'] = 'name';
            $d['indexes'] = [];

            return $d;
        }), 'rename_conflict', 'Save the renames in two steps');
    }

    public function test_adding_a_column_with_a_dropped_columns_name_is_allowed(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['columns'][2] = self::column('name', 'text', originalName: null, nullable: true)->toArray();
            $d['indexes'] = [$d['indexes'][0]];

            return $d;
        }));

        $this->assertCount(1, $changes->droppedColumns);
        $this->assertCount(1, $changes->addedColumns);
    }

    public function test_index_on_a_dropped_column_is_rejected(): void
    {
        $this->assertRejected($this->desired(function (array $d): array {
            unset($d['columns'][2]);
            $d['columns'] = array_values($d['columns']);

            return $d;
        }), 'invalid_definition', 'unknown column “name”');
    }

    public function test_index_on_a_renamed_column_uses_the_new_name(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['columns'][2]['name'] = 'full_name';
            $d['indexes'][1]['columns'] = ['full_name'];

            return $d;
        }));

        $this->assertSame([], $changes->droppedIndexes);
        $this->assertSame([], $changes->addedIndexes);
    }

    public function test_index_still_naming_a_renamed_columns_old_name_is_rejected(): void
    {
        $this->assertRejected($this->desired(function (array $d): array {
            $d['columns'][2]['name'] = 'full_name';

            return $d;
        }), 'invalid_definition', 'unknown column “name”');
    }

    public function test_changed_index_definition_is_drop_plus_add(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['indexes'][1]['columns'] = ['name', 'email'];

            return $d;
        }));

        $this->assertSame(['users_name'], array_map(static fn ($i): string => $i->name, $changes->droppedIndexes));
        $this->assertSame(['users_name'], array_map(static fn ($i): string => $i->name, $changes->addedIndexes));
    }

    public function test_renamed_index_is_a_rename(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['indexes'][1]['name'] = 'idx_name';

            return $d;
        }));

        $this->assertCount(1, $changes->renamedIndexes);
        $this->assertSame('users_name', $changes->renamedIndexes[0]['from']->name);
        $this->assertSame('idx_name', $changes->renamedIndexes[0]['to']->name);
    }

    public function test_editing_a_locked_index_is_rejected_but_dropping_it_is_allowed(): void
    {
        $current = self::table('t', [self::column('a', 'varchar(200)')], [], [self::index('prefix', ['a'], lockReason: 'Expression or prefix index')]);

        $edited = self::table('t', [self::column('a', 'varchar(200)')], [], [self::index('prefix2', ['a'], originalName: 'prefix', lockReason: 'Expression or prefix index')]);

        try {
            (new TableDiff)->compare($current, $edited);
            $this->fail('Expected the change to be rejected.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('invalid_definition', $exception->errorCode());
            $this->assertStringContainsString('cannot be edited here: Expression or prefix index', $exception->getMessage());
        }

        $dropped = (new TableDiff)->compare($current, self::table('t', [self::column('a', 'varchar(200)')]));
        $this->assertCount(1, $dropped->droppedIndexes);
    }

    public function test_editing_a_locked_column_is_rejected(): void
    {
        $current = self::table('t', [self::column('id'), self::column('g', 'int', lockReason: 'Generated column')]);
        $edited = self::table('t', [self::column('id'), self::column('g', 'bigint', lockReason: 'Generated column')]);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('“g” cannot be edited here: Generated column');
        (new TableDiff)->compare($current, $edited);
    }

    public function test_preserved_default_must_match_the_live_default(): void
    {
        $current = self::table('t', [self::column('id', default: new DefaultValue(DefaultKind::Preserved, "nextval('t_id_seq')"))]);
        $kept = self::table('t', [self::column('id', default: new DefaultValue(DefaultKind::Preserved, "nextval('t_id_seq')"))]);
        $forged = self::table('t', [self::column('id', default: new DefaultValue(DefaultKind::Preserved, 'pg_sleep(10)'))]);

        $this->assertTrue((new TableDiff)->compare($current, $kept)->isEmpty());

        $this->expectException(SchemaChangeRejectedException::class);
        (new TableDiff)->compare($current, $forged);
    }

    public function test_unknown_original_column_is_rejected(): void
    {
        $this->assertRejected($this->desired(function (array $d): array {
            $d['columns'][1]['originalName'] = 'ghost';

            return $d;
        }), 'invalid_definition', '“ghost”');
    }

    public function test_reordering_is_detected(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            [$d['columns'][1], $d['columns'][2]] = [$d['columns'][2], $d['columns'][1]];

            return $d;
        }));

        $this->assertTrue($changes->orderChanged);
        $this->assertSame(['id', 'name', 'email', 'team_id'], $changes->finalOrder);
    }

    public function test_appending_a_column_is_not_a_reorder(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['columns'][] = self::column('age', originalName: null, nullable: true)->toArray();

            return $d;
        }));

        $this->assertFalse($changes->orderChanged);
        $this->assertCount(1, $changes->addedColumns);
    }

    public function test_table_rename_and_options(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['name'] = 'people';
            $d['options']['comment'] = 'All people';

            return $d;
        }));

        $this->assertSame('people', $changes->renameTableTo);
        $this->assertNotNull($changes->options);
        $this->assertSame('All people', $changes->options['to']->comment);
    }

    public function test_primary_key_change(): void
    {
        $changes = $this->compare($this->desired(function (array $d): array {
            $d['primaryKey'] = ['id', 'email'];

            return $d;
        }));

        $this->assertSame(['from' => ['id'], 'to' => ['id', 'email']], $changes->primaryKey);
    }

    public function test_drop_column_warning_is_destructive(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            unset($d['columns'][3]);
            $d['columns'] = array_values($d['columns']);
            $d['foreignKeys'] = [];

            return $d;
        })), 'drop_column');

        $this->assertTrue($warning->destructive);
        $this->assertStringContainsString('team_id', $warning->message);
    }

    public function test_drop_index_warning_is_not_destructive(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['indexes'] = [$d['indexes'][0]];

            return $d;
        })), 'drop_index');

        $this->assertFalse($warning->destructive);
    }

    public function test_drop_foreign_key_warning_is_not_destructive(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['foreignKeys'] = [];

            return $d;
        })), 'drop_foreign_key');

        $this->assertFalse($warning->destructive);
    }

    public function test_drop_primary_key_warning_is_destructive(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['primaryKey'] = [];

            return $d;
        })), 'drop_primary_key');

        $this->assertTrue($warning->destructive);
    }

    public function test_narrow_type_warning_is_destructive(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['columns'][1]['type'] = 'varchar(20)';

            return $d;
        })), 'narrow_type');

        $this->assertTrue($warning->destructive);
    }

    public function test_narrowing_an_integer_type_warns(): void
    {
        $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['columns'][0]['type'] = 'smallint';

            return $d;
        })), 'narrow_type');
    }

    public function test_widening_gives_no_warning(): void
    {
        $this->assertSame([], $this->warnings($this->desired(function (array $d): array {
            $d['columns'][1]['type'] = 'varchar(255)';

            return $d;
        })));
    }

    public function test_type_family_warning_is_destructive(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['columns'][2]['type'] = 'int';

            return $d;
        })), 'type_family');

        $this->assertTrue($warning->destructive);
    }

    public function test_not_null_warning(): void
    {
        $warning = $this->warning($this->warnings($this->desired(function (array $d): array {
            $d['columns'][2]['nullable'] = false;

            return $d;
        })), 'not_null');

        $this->assertFalse($warning->destructive);
        $this->assertSame('Existing NULL values in “name” will make this fail or be converted, depending on the engine.', $warning->message);
    }

    public function test_a_client_cannot_unlock_or_forge_a_locked_index_definition(): void
    {
        $current = self::table('t', [self::column('a')], [], [self::index('expr', ['a'], lockReason: 'Expression or prefix index', definition: 'CREATE INDEX expr ON t (lower(a))')]);
        $forged = self::table('t', [self::column('a')], [], [self::index('expr', ['a'], definition: 'CREATE INDEX expr ON t (a); DROP TABLE x')]);

        $this->expectException(SchemaChangeRejectedException::class);
        (new TableDiff)->compare($current, $forged);
    }

    public function test_a_client_cannot_turn_a_column_into_a_generated_one(): void
    {
        $current = self::table('t', [self::column('a')]);
        $desired = TableDefinition::fromArray(['columns' => [['generationExpression' => 'a + 1'] + self::column('a')->toArray()]] + $current->toArray(), $current->table);

        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('generated columns cannot be edited here');
        (new TableDiff)->compare($current, $desired);
    }
}
