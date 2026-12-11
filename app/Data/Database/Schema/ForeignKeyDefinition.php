<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * A foreign key in the table designer. The referenced table is in the same database;
 * `referencedSchema` is used by engines with schemas.
 */
final readonly class ForeignKeyDefinition
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $referencedColumns
     */
    public function __construct(
        public string $name,
        public ?string $originalName,
        public array $columns,
        public ?string $referencedSchema,
        public string $referencedTable,
        public array $referencedColumns,
        public ?string $onUpdate = null,
        public ?string $onDelete = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: DefinitionInput::string($data, 'name'),
            originalName: DefinitionInput::nullableString($data, 'originalName'),
            columns: DefinitionInput::strings($data, 'columns'),
            referencedSchema: DefinitionInput::nullableString($data, 'referencedSchema'),
            referencedTable: DefinitionInput::string($data, 'referencedTable'),
            referencedColumns: DefinitionInput::strings($data, 'referencedColumns'),
            onUpdate: DefinitionInput::nullableString($data, 'onUpdate'),
            onDelete: DefinitionInput::nullableString($data, 'onDelete'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'originalName' => $this->originalName,
            'columns' => $this->columns,
            'referencedSchema' => $this->referencedSchema,
            'referencedTable' => $this->referencedTable,
            'referencedColumns' => $this->referencedColumns,
            'onUpdate' => $this->onUpdate,
            'onDelete' => $this->onDelete,
        ];
    }

    /**
     * What the foreign key is, without its name ("NO ACTION" and none are the same rule).
     *
     * @return array<string, mixed>
     */
    public function spec(): array
    {
        $rule = static fn (?string $rule): string => $rule === null || $rule === '' ? 'NO ACTION' : strtoupper($rule);

        return [
            'columns' => $this->columns,
            'referencedSchema' => $this->referencedSchema,
            'referencedTable' => $this->referencedTable,
            'referencedColumns' => $this->referencedColumns,
            'onUpdate' => $rule($this->onUpdate),
            'onDelete' => $rule($this->onDelete),
        ];
    }
}
