<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\SchemaLimits;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DefaultKind;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Schema\DefinitionValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DefinitionValidatorTest extends TestCase
{
    use SchemaFixtures;

    private function validate(TableDefinition $definition, ?SchemaLimits $limits = null): void
    {
        (new DefinitionValidator)->validate($definition, $limits ?? new SchemaLimits, 64, DefinitionValidator::TYPE_BASE);
    }

    private function assertRejected(TableDefinition $definition, string $message, ?SchemaLimits $limits = null): void
    {
        try {
            $this->validate($definition, $limits);
            $this->fail('Expected the definition to be rejected.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('invalid_definition', $exception->errorCode());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function test_accepts_a_valid_table(): void
    {
        $this->validate(self::table('t', [self::column('id'), self::column('name', 'varchar(20)')], ['id'], [self::index('t_name', ['name'])]));
        $this->addToAssertionCount(1);
    }

    public function test_rejects_a_table_without_columns(): void
    {
        $this->assertRejected(self::table('t', []), 'A table needs at least one column.');
    }

    public function test_rejects_duplicate_column_names_case_insensitively(): void
    {
        $this->assertRejected(self::table('t', [self::column('Name'), self::column('name')]), 'more than once');
    }

    public function test_rejects_empty_and_too_long_names(): void
    {
        $this->assertRejected(self::table('t', [self::column('')]), 'name');
        $this->assertRejected(self::table('t', [self::column(str_repeat('x', 65))]), 'longer than 64');
    }

    public function test_rejects_index_on_unknown_column(): void
    {
        $this->assertRejected(self::table('t', [self::column('id')], [], [self::index('i', ['nope'])]), 'unknown column');
    }

    public function test_rejects_primary_key_and_foreign_key_on_unknown_columns(): void
    {
        $this->assertRejected(self::table('t', [self::column('id')], ['nope']), 'unknown column');
        $this->assertRejected(self::table('t', [self::column('id')], [], [], [self::foreignKey('f', ['nope'], 'o', ['id'])]), 'unknown column');
    }

    public function test_rejects_preserved_default_on_new_column(): void
    {
        $this->assertRejected(
            self::table('t', [self::column('id', originalName: null, default: new DefaultValue(DefaultKind::Preserved, 'nextval(\'x\')'))]),
            'kept',
        );
    }

    public function test_enforces_limits(): void
    {
        $this->assertRejected(self::table('t', [self::column('a'), self::column('b')]), 'At most 1 column', new SchemaLimits(maxColumns: 1));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function types(): array
    {
        return [
            'varchar' => ['varchar(255)', true],
            'numeric' => ['numeric(10, 2)', true],
            'two words' => ['double precision', true],
            'injection' => ['int; drop table x', false],
            'comment' => ['varchar(255)--', false],
            'stray paren' => ['text)', false],
            'empty' => ['', false],
        ];
    }

    #[DataProvider('types')]
    public function test_type_grammar(string $type, bool $valid): void
    {
        $this->assertSame($valid, preg_match(DefinitionValidator::TYPE_BASE, $type) === 1);
    }

    public function test_rejects_a_column_whose_type_does_not_match_the_grammar(): void
    {
        $this->assertRejected(self::table('t', [self::column('id', 'int; drop table x', originalName: null)]), 'type');
    }

    public function test_existing_columns_keep_the_type_the_database_reported(): void
    {
        // e.g. PostgreSQL's "timestamp(3) with time zone": checked only when it changes.
        $this->validate(self::table('t', [self::column('at', 'timestamp(3) with time zone')]));
        $this->addToAssertionCount(1);
    }

    public function test_rejects_new_locked_or_generated_columns(): void
    {
        $this->assertRejected(self::table('t', [self::column('id', 'anything; drop', originalName: null, lockReason: 'Generated column')]), 'cannot be created here');
    }

    public function test_rejects_new_indexes_with_a_raw_definition(): void
    {
        $this->assertRejected(
            self::table('t', [self::column('id')], [], [self::index('i', ['id'], originalName: null, definition: 'CREATE INDEX i ON t (id); DROP TABLE t')]),
            'cannot be created here',
        );
    }
}
