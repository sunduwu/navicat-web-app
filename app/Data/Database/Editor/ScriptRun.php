<?php

declare(strict_types=1);

namespace App\Data\Database\Editor;

/**
 * The outcome of one editor run.
 */
final readonly class ScriptRun
{
    /**
     * @param  list<StatementOutcome>  $outcomes  Statements that ran, in order.
     * @param  int  $statementCount  Statements in the run, including those that did not run.
     * @param  bool  $transactionRolledBack  A transaction the script opened was still open at the end and was rolled back.
     * @param  bool  $readOnly  Statements ran in the engine's read-only mode (the user may not modify data).
     */
    public function __construct(
        public string $runId,
        public ?string $database,
        public array $outcomes,
        public int $statementCount,
        public float $totalTimeMs,
        public bool $cancelled,
        public bool $transactionRolledBack,
        public bool $readOnly,
    ) {}

    public function failedCount(): int
    {
        return count(array_filter($this->outcomes, static fn (StatementOutcome $outcome): bool => $outcome->failed()));
    }

    public function notRunCount(): int
    {
        return $this->statementCount - count($this->outcomes);
    }

    public function firstError(): ?StatementOutcome
    {
        foreach ($this->outcomes as $outcome) {
            if ($outcome->failed()) {
                return $outcome;
            }
        }

        return null;
    }

    public function affectedRows(): ?int
    {
        $total = null;

        foreach ($this->outcomes as $outcome) {
            if ($outcome->result?->affectedRows !== null) {
                $total = ($total ?? 0) + $outcome->result->affectedRows;
            }
        }

        return $total;
    }

    public function status(): string
    {
        return match (true) {
            $this->cancelled => 'cancelled',
            $this->failedCount() > 0 => 'error',
            default => 'success',
        };
    }
}
