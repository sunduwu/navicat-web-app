<?php

declare(strict_types=1);

namespace App\Data\Database\Objects;

/**
 * How applying an ObjectSavePlan ended.
 */
final readonly class ObjectApplyResult
{
    /**
     * @param  list<string>  $applied  Statements that ran and stayed (after a rollback: none).
     * @param  ?bool  $restored  MySQL: whether the original was recreated after a failure; null when no restore was needed.
     * @param  ?string  $routineId  PostgreSQL: the oid of the routine the save created or replaced.
     * @param  ?string  $original  MySQL: the original definition, when it could not be restored.
     */
    public function __construct(
        public bool $succeeded,
        public array $applied,
        public ?int $failedIndex = null,
        public ?string $errorCode = null,
        public ?string $message = null,
        public ?bool $restored = null,
        public float $timeMs = 0.0,
        public ?string $routineId = null,
        public ?string $original = null,
    ) {}

    public function status(): string
    {
        return match (true) {
            $this->succeeded => 'succeeded',
            $this->applied === [] => 'failed',
            default => 'partial',
        };
    }
}
