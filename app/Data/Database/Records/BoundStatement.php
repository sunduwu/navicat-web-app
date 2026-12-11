<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

/**
 * SQL with positional placeholders (?) and the values to bind to them, in order.
 */
final readonly class BoundStatement
{
    /**
     * @param  list<scalar|null>  $bindings
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}
}
