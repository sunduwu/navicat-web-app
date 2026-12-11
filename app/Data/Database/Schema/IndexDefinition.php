<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Enums\IndexKind;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * An index or unique key in the table designer.
 *
 * - `constraint`: an existing PostgreSQL UNIQUE constraint (dropped with DROP
 *   CONSTRAINT); false for plain indexes.
 * - A locked index (expression, prefix-length or partial) may be dropped or kept
 *   unchanged; `definition` holds its CREATE INDEX statement where the engine gives one
 *   (SQLite recreates it verbatim after a rebuild).
 */
final readonly class IndexDefinition
{
    /**
     * @param  list<string>  $columns
     */
    public function __construct(
        public string $name,
        public ?string $originalName,
        public array $columns,
        public IndexKind $kind = IndexKind::Index,
        public ?string $method = null,
        public bool $constraint = false,
        public ?string $lockReason = null,
        public ?string $definition = null,
    ) {}

    public function locked(): bool
    {
        return $this->lockReason !== null;
    }

    public function unique(): bool
    {
        return $this->kind === IndexKind::Unique;
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function fromArray(array $data): self
    {
        $kind = IndexKind::tryFrom(DefinitionInput::string($data, 'kind')) ?? throw DefinitionInput::invalid('index.kind');

        return new self(
            name: DefinitionInput::string($data, 'name'),
            originalName: DefinitionInput::nullableString($data, 'originalName'),
            columns: DefinitionInput::strings($data, 'columns'),
            kind: $kind,
            method: DefinitionInput::nullableString($data, 'method'),
            constraint: DefinitionInput::bool($data, 'constraint'),
            lockReason: DefinitionInput::nullableString($data, 'lockReason'),
            definition: DefinitionInput::nullableString($data, 'definition'),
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
            'kind' => $this->kind->value,
            'method' => $this->method,
            'constraint' => $this->constraint,
            'lockReason' => $this->lockReason,
            'definition' => $this->definition,
        ];
    }

    /**
     * What the index is, without its name.
     *
     * @return array<string, mixed>
     */
    public function spec(): array
    {
        return ['columns' => $this->columns, 'kind' => $this->kind->value, 'method' => $this->method === null ? null : strtolower($this->method)];
    }
}
