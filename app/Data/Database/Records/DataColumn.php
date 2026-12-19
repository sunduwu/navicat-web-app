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
        public ?string $collation = null,
        /** Why the engine does not let the viewer write it (RecordEditorInterface::columnReadOnlyReason()). */
        public ?string $readOnly = null,
        /** Hidden by the engine (CockroachDB's rowid): read for row keys, not shown by default. */
        public bool $hidden = false,
    ) {}

    public function writable(): bool
    {
        return ! $this->generated && ! $this->binary && $this->readOnly === null;
    }

    /**
     * Why it cannot be written, or null.
     */
    public function readOnlyReason(): ?string
    {
        return match (true) {
            $this->generated => 'generated',
            $this->binary => 'binary',
            default => $this->readOnly,
        };
    }
}
