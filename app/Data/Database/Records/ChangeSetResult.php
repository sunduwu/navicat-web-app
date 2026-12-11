<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

/**
 * Outcome of applying (or previewing) the data viewer's pending edits. They are applied
 * in one transaction: either all of them or, on the first failure, none.
 */
final readonly class ChangeSetResult
{
    /**
     * @param  list<string>  $preview  The statements, with values as literals (dry runs).
     */
    public function __construct(
        public bool $succeeded,
        public bool $dryRun = false,
        public array $preview = [],
        public int $inserted = 0,
        public int $updated = 0,
        public int $deleted = 0,
        public ?int $failedIndex = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?string $sqlState = null,
        public float $timeMs = 0.0,
    ) {}

    /**
     * @param  list<string>  $statements
     */
    public static function preview(array $statements): self
    {
        return new self(true, dryRun: true, preview: $statements);
    }

    public static function failed(int $index, string $code, string $message, ?string $sqlState, float $timeMs): self
    {
        return new self(false, failedIndex: $index, errorCode: $code, errorMessage: $message, sqlState: $sqlState, timeMs: $timeMs);
    }

    public function status(): string
    {
        return $this->succeeded ? 'applied' : 'failed';
    }
}
