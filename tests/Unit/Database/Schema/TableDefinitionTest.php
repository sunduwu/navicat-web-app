<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Exceptions\Database\SchemaChangeRejectedException;
use PHPUnit\Framework\TestCase;

class TableDefinitionTest extends TestCase
{
    use SchemaFixtures;

    private function sample(): TableDefinition
    {
        return self::table(
            'users',
            [
                self::column('id', 'int unsigned', autoIncrement: true),
                self::column('email', 'varchar(255)', collation: 'utf8mb4_bin', charset: 'utf8mb4', comment: 'login'),
                self::column('created_at', 'timestamp', nullable: true, default: new DefaultValue(DefaultKind::Expression, 'CURRENT_TIMESTAMP'), onUpdate: 'CURRENT_TIMESTAMP'),
            ],
            ['id'],
            [self::index('users_email_unique', ['email'], IndexKind::Unique)],
            [self::foreignKey('users_team_fk', ['id'], 'teams', ['id'])],
            new TableOptions('People', 'InnoDB', 'utf8mb4', 'utf8mb4_general_ci'),
        );
    }

    public function test_round_trips_through_array_and_version_is_stable(): void
    {
        $definition = $this->sample();

        $copy = TableDefinition::fromArray($definition->toArray(), new TableReference('users', null, 'db'));

        $this->assertEquals($definition, $copy);
        $this->assertSame($definition->version(), $copy->version());
        $this->assertSame(64, strlen($definition->version()));
    }

    public function test_from_array_takes_the_name_from_the_data(): void
    {
        $data = $this->sample()->toArray();
        $data['name'] = 'people';

        $copy = TableDefinition::fromArray($data, new TableReference('users', null, 'db'));

        $this->assertSame('people', $copy->table->name);
        $this->assertSame('db', $copy->table->database);
    }

    public function test_version_changes_when_a_column_changes(): void
    {
        $data = $this->sample()->toArray();
        $data['columns'][1]['type'] = 'varchar(100)';

        $changed = TableDefinition::fromArray($data, new TableReference('users', null, 'db'));

        $this->assertNotSame($this->sample()->version(), $changed->version());
    }

    public function test_from_array_rejects_malformed_data(): void
    {
        $data = $this->sample()->toArray();
        $data['columns'][0]['default'] = ['kind' => 'bogus'];

        $this->expectException(SchemaChangeRejectedException::class);
        TableDefinition::fromArray($data, new TableReference('users', null, 'db'));
    }
}
