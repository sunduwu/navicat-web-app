<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * Table-level options: the comment (where the engine has one), and the storage
 * engine, default charset and collation (MySQL/MariaDB only; null elsewhere).
 */
final readonly class TableOptions
{
    public function __construct(
        public ?string $comment = null,
        public ?string $engine = null,
        public ?string $charset = null,
        public ?string $collation = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function fromArray(array $data): self
    {
        return new self(
            DefinitionInput::nullableString($data, 'comment'),
            DefinitionInput::nullableString($data, 'engine'),
            DefinitionInput::nullableString($data, 'charset'),
            DefinitionInput::nullableString($data, 'collation'),
        );
    }

    /**
     * @return array{comment: string|null, engine: string|null, charset: string|null, collation: string|null}
     */
    public function toArray(): array
    {
        return ['comment' => $this->comment, 'engine' => $this->engine, 'charset' => $this->charset, 'collation' => $this->collation];
    }
}
