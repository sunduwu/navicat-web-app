<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

final readonly class ResultColumn
{
    /**
     * @param  string  $name  Column label as returned (duplicates are possible, e.g. "SELECT a.id, b.id").
     * @param  string|null  $nativeType  Engine type name when the driver can report it.
     * @param  TableReferenceHint|null  $source  Originating table/column, used later for editable result sets.
     */
    public function __construct(
        public string $name,
        public ?string $nativeType = null,
        public ?TableReferenceHint $source = null,
    ) {}
}
