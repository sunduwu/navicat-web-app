<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

/**
 * A column as the table data viewer shows and edits it.
 */
final readonly class DataColumn
{
    public function __construct(
        public string $name,
        public string $dataType,
        public bool $nullable,
        public ?string $default,
        public bool $autoIncrement,
        public bool $primaryKey,
        /** Computed by the server (generated / computed column): never written. */
        public bool $generated,
        /** Holds bytes: shown as binary, not edited as text. */
        public bool $binary,
    ) {}

    public function writable(): bool
    {
        return ! $this->generated && ! $this->binary;
    }
}
