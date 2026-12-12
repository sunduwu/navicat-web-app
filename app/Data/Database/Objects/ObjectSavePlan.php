<?php

declare(strict_types=1);

namespace App\Data\Database\Objects;

use App\Data\Database\Schema\SchemaWarning;

/**
 * The statements that save an object's new CREATE statement, as one engine runs them.
 */
final readonly class ObjectSavePlan
{
    /**
     * @param  list<string>  $statements
     * @param  list<SchemaWarning>  $warnings
     * @param  string  $path  create, replace, drop_create or copy.
     * @param  list<string>  $restore  MySQL: run when a statement after the DROP fails (the original definition).
     * @param  ?int  $dropIndex  Index of the DROP of the original in $statements; restore applies only after it.
     * @param  ?string  $dropOldOverload  PostgreSQL: runs after the statements only when they created a new overload.
     * @param  list<string>  $cleanup  MySQL: run when a statement before $dropIndex fails after the first one ran (drops the temporary copy).
     * @param  ?string  $replacedRoutine  PostgreSQL: the oid of the overload the statement may replace; replacing any other one is undone.
     * @param  array<string, string>  $session  MySQL: session variables (sql_mode, collation_connection) the object was created with; the statements and the restore run with them.
     */
    public function __construct(
        public array $statements,
        public array $warnings,
        public bool $atomic,
        public string $path,
        public array $restore = [],
        public ?int $dropIndex = null,
        public ?string $dropOldOverload = null,
        public array $cleanup = [],
        public ?string $replacedRoutine = null,
        public array $session = [],
    ) {}

    /**
     * This plan with more statements at the end, in the same transaction.
     *
     * @param  list<string>  $statements
     */
    public function followedBy(array $statements): self
    {
        return $this->copy([...$this->statements, ...$statements], $this->session);
    }

    /**
     * @param  array<string, string>  $session
     */
    public function withSession(array $session): self
    {
        return $this->copy($this->statements, $session);
    }

    /**
     * @param  list<string>  $statements
     * @param  array<string, string>  $session
     */
    private function copy(array $statements, array $session): self
    {
        return new self($statements, $this->warnings, $this->atomic, $this->path, $this->restore, $this->dropIndex, $this->dropOldOverload, $this->cleanup, $this->replacedRoutine, $session);
    }

    /**
     * Binds a preview to the apply: every field that changes what runs is part of it.
     */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'statements' => $this->statements,
            'warnings' => array_map(static fn (SchemaWarning $warning): array => [$warning->code, $warning->message, $warning->destructive], $this->warnings),
            'atomic' => $this->atomic,
            'path' => $this->path,
            'restore' => $this->restore,
            'dropIndex' => $this->dropIndex,
            'dropOldOverload' => $this->dropOldOverload,
            'cleanup' => $this->cleanup,
            'replacedRoutine' => $this->replacedRoutine,
            'session' => $this->session,
        ]));
    }

    public function destructive(): bool
    {
        foreach ($this->warnings as $warning) {
            if ($warning->destructive) {
                return true;
            }
        }

        return false;
    }
}
