<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

/**
 * What the current user may do with a table's rows, and why not when they may not.
 */
final readonly class TableEditing
{
    public function __construct(
        public bool $insert,
        public bool $update,
        public bool $delete,
        public ?string $reason = null,
    ) {}

    public static function none(string $reason): self
    {
        return new self(false, false, false, $reason);
    }
}
