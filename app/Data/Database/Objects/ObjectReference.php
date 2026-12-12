<?php

declare(strict_types=1);

namespace App\Data\Database\Objects;

use App\Enums\DatabaseObjectType;

/**
 * A view, materialized view, procedure, function or trigger in a database (and schema).
 */
final readonly class ObjectReference
{
    /**
     * @param  ?string  $table  Triggers: the table they belong to.
     * @param  ?string  $lookupName  Routines: the specific name that identifies the overload (PostgreSQL).
     */
    public function __construct(
        public string $database,
        public ?string $schema,
        public DatabaseObjectType $kind,
        public string $name,
        public ?string $table = null,
        public ?string $lookupName = null,
    ) {}

    /**
     * The same object under another name (a copy or a rename): the overload lookup no
     * longer applies.
     */
    public function withName(string $name): self
    {
        return new self($this->database, $this->schema, $this->kind, $name, $this->table, $name === $this->name ? $this->lookupName : null);
    }
}
