<?php

declare(strict_types=1);

namespace App\Data\Database\Objects;

use App\Data\Database\Query\QueryResult;

/**
 * What running a procedure or function returned.
 */
final readonly class RoutineRunResult
{
    /**
     * @param  list<QueryResult>  $resultSets
     * @param  array<string, ?string>  $outValues  OUT and INOUT parameters after the call, by name.
     * @param  string  $call  The call as run, with placeholders instead of the arguments.
     */
    public function __construct(
        public array $resultSets,
        public array $outValues,
        public float $executionTimeMs,
        public string $call,
        public bool $resultSetsOmitted = false,
    ) {}
}
