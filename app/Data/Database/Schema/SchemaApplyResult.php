<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

/**
 * The outcome of running a schema change plan.
 *
 * `applied` lists the statements that took effect: all of them on success; on a
 * failure, none for atomic plans (rolled back) and those already run otherwise
 * (MySQL DDL commits each statement). `failedIndex` is the failing statement's index.
 */
final readonly class SchemaApplyResult
{
    /**
     * @param  list<string>  $applied
     */
    public function __construct(
        public bool $succeeded,
        public array $applied,
        public ?int $failedIndex = null,
        public ?string $errorCode = null,
        public ?string $message = null,
        public float $timeMs = 0.0,
    ) {}

    public function status(): string
    {
        return $this->succeeded ? 'succeeded' : 'failed';
    }
}
