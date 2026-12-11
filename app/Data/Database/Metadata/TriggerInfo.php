<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

final readonly class TriggerInfo
{
    /**
     * @param  string  $table  Table (or view) the trigger is defined on.
     * @param  string|null  $timing  BEFORE, AFTER or INSTEAD OF.
     * @param  list<string>  $events  INSERT, UPDATE, DELETE, TRUNCATE.
     * @param  bool|null  $enabled  Null when the engine has no enable/disable state.
     */
    public function __construct(
        public string $name,
        public ?string $schema,
        public string $table,
        public ?string $timing = null,
        public array $events = [],
        public ?bool $enabled = null,
    ) {}
}
