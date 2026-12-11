<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Enums\IndexKind;

/**
 * Small builders for schema definitions in tests.
 */
trait SchemaFixtures
{
    protected static function column(string $name, string $type = 'int', ?string $originalName = '__same__', bool $nullable = false, ?DefaultValue $default = null, bool $autoIncrement = false, ?string $lockReason = null, ?string $collation = null, ?string $charset = null, ?string $onUpdate = null, ?string $comment = null): ColumnDefinition
    {
        return new ColumnDefinition(
            name: $name,
            originalName: $originalName === '__same__' ? $name : $originalName,
            type: $type,
            nullable: $nullable,
            default: $default ?? DefaultValue::none(),
            autoIncrement: $autoIncrement,
            comment: $comment,
            charset: $charset,
            collation: $collation,
            onUpdate: $onUpdate,
            lockReason: $lockReason,
        );
    }

    /**
     * @param  list<string>  $columns
     */
    protected static function index(string $name, array $columns, IndexKind $kind = IndexKind::Index, ?string $originalName = '__same__', bool $constraint = false, ?string $lockReason = null, ?string $definition = null): IndexDefinition
    {
        return new IndexDefinition($name, $originalName === '__same__' ? $name : $originalName, $columns, $kind, null, $constraint, $lockReason, $definition);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $referencedColumns
     */
    protected static function foreignKey(string $name, array $columns, string $referencedTable, array $referencedColumns, ?string $originalName = '__same__', ?string $referencedSchema = null): ForeignKeyDefinition
    {
        return new ForeignKeyDefinition($name, $originalName === '__same__' ? $name : $originalName, $columns, $referencedSchema, $referencedTable, $referencedColumns, 'NO ACTION', 'CASCADE');
    }

    /**
     * @param  list<ColumnDefinition>  $columns
     * @param  list<string>  $primaryKey
     * @param  list<IndexDefinition>  $indexes
     * @param  list<ForeignKeyDefinition>  $foreignKeys
     */
    protected static function table(string $name, array $columns, array $primaryKey = [], array $indexes = [], array $foreignKeys = [], ?TableOptions $options = null, ?string $schema = null, string $database = 'db', ?string $originalSql = null): TableDefinition
    {
        return new TableDefinition(
            new TableReference($name, $schema, $database),
            $columns,
            $primaryKey,
            $indexes,
            $foreignKeys,
            $options ?? new TableOptions,
            originalSql: $originalSql,
        );
    }
}
