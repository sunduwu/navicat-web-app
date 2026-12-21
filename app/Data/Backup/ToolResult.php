<?php

declare(strict_types=1);

namespace App\Data\Backup;

/**
 * How a tool run ended: its exit code and the last stderr lines, secrets removed.
 */
final readonly class ToolResult
{
    /**
     * @param  list<string>  $stderrTail
     */
    public function __construct(
        public int $exitCode,
        public array $stderrTail,
    ) {}

    public function succeeded(): bool
    {
        return $this->exitCode === 0;
    }

    /** The last line that reads like an error, else the last line. */
    public function lastError(): ?string
    {
        foreach (array_reverse($this->stderrTail) as $line) {
            if (preg_match('/\b(error|fatal|failed|denied|unknown|could not)\b/i', $line) === 1) {
                return $line;
            }
        }

        return $this->stderrTail === [] ? null : $this->stderrTail[array_key_last($this->stderrTail)];
    }
}
