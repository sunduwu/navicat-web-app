<?php

declare(strict_types=1);

namespace App\Data\Database\Editor;

use App\Data\Database\Query\QueryResult;
use App\Support\Sql\SqlStatement;

/**
 * How one statement of a run ended.
 */
final readonly class StatementOutcome
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /**
     * @param  bool  $rowsOmitted  The statement returned rows, but the run's result-set or
     *                             row budget was spent: they were not sent.
     * @param  list<int>  $omittedParts  Positions in $result->moreResults whose rows were not
     *                                   sent for the same reason.
     */
    public function __construct(
        public int $index,
        public SqlStatement $statement,
        public string $status,
        public ?QueryResult $result = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?string $sqlState = null,
        public ?string $engineCode = null,
        public float $executionTimeMs = 0.0,
        public bool $rowsOmitted = false,
        public array $omittedParts = [],
    ) {}

    public function failed(): bool
    {
        return $this->status !== self::SUCCEEDED;
    }
}
