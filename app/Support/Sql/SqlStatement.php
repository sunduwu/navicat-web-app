<?php

declare(strict_types=1);

namespace App\Support\Sql;

/**
 * One statement of a script and where it sits in the script.
 *
 * Lines and columns are 1-based. Columns count UTF-16 code units, like the browser's
 * editor does, so a range can be highlighted without converting. The end position is
 * just after the statement's last character (the delimiter is not included).
 */
final readonly class SqlStatement
{
    public function __construct(
        public string $sql,
        public int $startLine,
        public int $startColumn,
        public int $endLine,
        public int $endColumn,
    ) {}

    /**
     * Whether the position falls inside the statement (both ends included).
     */
    public function contains(int $line, int $column): bool
    {
        return self::compare($line, $column, $this->startLine, $this->startColumn) >= 0
            && self::compare($line, $column, $this->endLine, $this->endColumn) <= 0;
    }

    public function endsBefore(int $line, int $column): bool
    {
        return self::compare($this->endLine, $this->endColumn, $line, $column) <= 0;
    }

    /**
     * @return array{startLine: int, startColumn: int, endLine: int, endColumn: int}
     */
    public function range(): array
    {
        return [
            'startLine' => $this->startLine,
            'startColumn' => $this->startColumn,
            'endLine' => $this->endLine,
            'endColumn' => $this->endColumn,
        ];
    }

    private static function compare(int $lineA, int $columnA, int $lineB, int $columnB): int
    {
        return $lineA <=> $lineB ?: $columnA <=> $columnB;
    }
}
