<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * A column in the table designer.
 *
 * - `originalName` is the column's name in the live table (null for a new column):
 *   a rename keeps it, so it is never mistaken for drop + add.
 * - `type` is the whole type token (varchar(255), int unsigned, enum('a','b'),
 *   numeric(10,2)…), checked against the engine's type grammar, never raw SQL.
 * - charset, collation and onUpdate are restated whenever the column is (MySQL).
 * - A locked column (generated) may be dropped or kept unchanged, never edited.
 */
final readonly class ColumnDefinition
{
    public function __construct(
        public string $name,
        public ?string $originalName,
        public string $type,
        public bool $nullable,
        public DefaultValue $default,
        public bool $autoIncrement = false,
        public ?string $comment = null,
        public ?string $charset = null,
        public ?string $collation = null,
        public ?string $onUpdate = null,
        public ?string $generationExpression = null,
        public ?string $lockReason = null,
    ) {}

    public function locked(): bool
    {
        return $this->lockReason !== null;
    }

    public function isNew(): bool
    {
        return $this->originalName === null;
    }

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
            type: DefinitionInput::string($data, 'type'),
            nullable: DefinitionInput::bool($data, 'nullable'),
            default: DefaultValue::fromArray(DefinitionInput::array($data, 'default')),
            autoIncrement: DefinitionInput::bool($data, 'autoIncrement'),
            comment: DefinitionInput::nullableString($data, 'comment'),
            charset: DefinitionInput::nullableString($data, 'charset'),
            collation: DefinitionInput::nullableString($data, 'collation'),
            onUpdate: DefinitionInput::nullableString($data, 'onUpdate'),
            generationExpression: DefinitionInput::nullableString($data, 'generationExpression'),
            lockReason: DefinitionInput::nullableString($data, 'lockReason'),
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
            'type' => $this->type,
            'nullable' => $this->nullable,
            'default' => $this->default->toArray(),
            'autoIncrement' => $this->autoIncrement,
            'comment' => $this->comment,
            'charset' => $this->charset,
            'collation' => $this->collation,
            'onUpdate' => $this->onUpdate,
            'generationExpression' => $this->generationExpression,
            'lockReason' => $this->lockReason,
        ];
    }

    /**
     * Everything but the names: equal specs need no ALTER beyond a rename.
     *
     * @return array<string, mixed>
     */
    public function spec(): array
    {
        $data = $this->toArray();
        unset($data['name'], $data['originalName'], $data['lockReason']);

        return $data;
    }
}
