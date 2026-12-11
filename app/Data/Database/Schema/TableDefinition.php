<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Data\Database\Metadata\TableReference;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * The full editable model of one table in the table designer (Phase 6A).
 *
 * The server reads it from the live table and hands it out with its version(); the
 * designer sends back the desired model and that version, so a table changed in the
 * meantime is detected instead of overwritten.
 *
 * - `checkConstraints` are read-only (shown, never edited).
 * - `originalSql` is the CREATE TABLE statement where the engine keeps one (SQLite),
 *   used to refuse rebuilds that would lose what the model cannot hold.
 */
final readonly class TableDefinition
{
    /**
     * @param  list<ColumnDefinition>  $columns
     * @param  list<string>  $primaryKey
     * @param  list<IndexDefinition>  $indexes
     * @param  list<ForeignKeyDefinition>  $foreignKeys
     * @param  list<string>  $checkConstraints
     */
    public function __construct(
        public TableReference $table,
        public array $columns,
        public array $primaryKey,
        public array $indexes,
        public array $foreignKeys,
        public TableOptions $options,
        public ?string $primaryKeyName = null,
        public array $checkConstraints = [],
        public ?string $originalSql = null,
    ) {}

    /**
     * The name comes from the data (a rename changes it); the database and schema from
     * `$table`, the table being edited (or the place a new table goes).
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function fromArray(array $data, TableReference $table): self
    {
        $name = DefinitionInput::nullableString($data, 'name');

        return new self(
            new TableReference($name !== null && $name !== '' ? $name : $table->name, $table->schema, $table->database),
            array_map(ColumnDefinition::fromArray(...), DefinitionInput::arrays($data, 'columns')),
            DefinitionInput::strings($data, 'primaryKey'),
            array_map(IndexDefinition::fromArray(...), DefinitionInput::arrays($data, 'indexes')),
            array_map(ForeignKeyDefinition::fromArray(...), DefinitionInput::arrays($data, 'foreignKeys')),
            TableOptions::fromArray(DefinitionInput::array($data, 'options')),
            DefinitionInput::nullableString($data, 'primaryKeyName'),
            DefinitionInput::strings($data, 'checkConstraints'),
            DefinitionInput::nullableString($data, 'originalSql'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->table->name,
            'columns' => array_map(static fn (ColumnDefinition $column): array => $column->toArray(), $this->columns),
            'primaryKey' => $this->primaryKey,
            'primaryKeyName' => $this->primaryKeyName,
            'indexes' => array_map(static fn (IndexDefinition $index): array => $index->toArray(), $this->indexes),
            'foreignKeys' => array_map(static fn (ForeignKeyDefinition $key): array => $key->toArray(), $this->foreignKeys),
            'options' => $this->options->toArray(),
            'checkConstraints' => $this->checkConstraints,
            'originalSql' => $this->originalSql,
        ];
    }

    /**
     * sha256 of the canonical JSON: equal for equal definitions.
     */
    public function version(): string
    {
        return hash('sha256', (string) json_encode([
            'schema' => $this->table->schema,
            'database' => $this->table->database,
            'definition' => $this->toArray(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function column(string $name): ?ColumnDefinition
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }
}
