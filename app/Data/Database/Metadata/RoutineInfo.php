<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

use App\Enums\DatabaseObjectType;

/**
 * A stored procedure or function.
 */
final readonly class RoutineInfo
{
    /**
     * @param  DatabaseObjectType  $kind  Procedure or Function.
     * @param  string  $specificName  Identifies one routine when names are overloaded
     *                                (PostgreSQL: the function's oid; MySQL: its name).
     * @param  string|null  $arguments  Argument list as the engine prints it, e.g. "IN id int".
     * @param  string|null  $returnType  Functions only.
     */
    public function __construct(
        public string $name,
        public ?string $schema,
        public DatabaseObjectType $kind,
        public string $specificName,
        public ?string $arguments = null,
        public ?string $returnType = null,
        public ?string $language = null,
        public ?string $comment = null,
    ) {}
}
