<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

final readonly class ColumnInfo
{
    /**
     * @param  string  $dataType  Native type as the engine reports it, e.g. "varchar(255)", "numeric(10,2)", "NVARCHAR(MAX)".
     *                            Engine types are NOT normalised to a common type system.
     * @param  string|null  $defaultExpression  Raw default expression as stored by the engine (may be a function call).
     * @param  string|null  $generationExpression  Expression of a generated/computed column.
     */
    public function __construct(
        public string $name,
        public int $position,
        public string $dataType,
        public bool $nullable,
        public ?string $defaultExpression = null,
        public bool $autoIncrement = false,
        public bool $primaryKey = false,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public ?string $collation = null,
        public ?string $comment = null,
        public ?string $generationExpression = null,
        /** Left out of SELECT * by the engine (CockroachDB's rowid): not shown by default. */
        public bool $hidden = false,
    ) {}
}
