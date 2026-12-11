<?php

declare(strict_types=1);

namespace App\Data\Database\Editor;

/**
 * What the editor asked to run.
 *
 * With a cursor, only the statement at that position runs (Ctrl+Shift+Enter); without
 * one, every statement of $sql runs. A selection is sent as $sql by itself.
 */
final readonly class ScriptRequest
{
    public function __construct(
        public string $runId,
        public string $sql,
        public ?string $database = null,
        public ?int $maxRows = null,
        public bool $stopOnError = true,
        public ?int $cursorLine = null,
        public ?int $cursorColumn = null,
    ) {}

    public function runsCurrentStatementOnly(): bool
    {
        return $this->cursorLine !== null && $this->cursorColumn !== null;
    }
}
