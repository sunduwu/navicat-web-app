<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * How the rows of an import went.
 */
final readonly class RowImportOutcome
{
    /**
     * @param  string|null  $errorCode  Why nothing was kept; null when the rows were committed.
     * @param  list<array{position: int, column: string|null, reason: string}>  $badRows  The first ImportLimits::MAX_REPORTED.
     * @param  list<string>  $warnings
     * @param  bool  $rejected  Whether a file of rejected rows was written.
     */
    public function __construct(
        public ?string $errorCode,
        public ?string $message,
        public array $badRows,
        public array $warnings,
        public bool $rejected,
    ) {}
}
