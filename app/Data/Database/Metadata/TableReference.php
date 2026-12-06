<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

use InvalidArgumentException;

/**
 * Fully-qualified pointer to a table-like object. Schema and database are optional
 * because not every engine has them (MySQL: database only; SQLite: neither, or an
 * attached database name; PostgreSQL/SQL Server/Oracle: schema).
 */
final readonly class TableReference
{
    public function __construct(
        public string $name,
        public ?string $schema = null,
        public ?string $database = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Table name must not be empty.');
        }
    }

    /**
     * Unquoted dotted name for display only. Never use it to build SQL; drivers quote
     * each part with quoteIdentifier().
     */
    public function displayName(): string
    {
        return implode('.', array_filter([$this->database, $this->schema, $this->name], static fn (?string $part): bool => $part !== null && $part !== ''));
    }
}
