<?php

declare(strict_types=1);

namespace App\Support\Sql;

use App\Data\Import\ImportLimits;
use App\Exceptions\Import\ImportFailedException;

/**
 * The statements of an SQL file, read a block at a time: the file is never in memory,
 * one statement at most ImportLimits::MAX_ROW_BYTES. Statements, lines and columns are
 * those SqlSplitter::split() gives for the whole file.
 */
final class SqlFileReader
{
    private int $bytesRead = 0;

    /**
     * @param  positive-int  $blockBytes
     */
    public function __construct(
        private readonly string $path,
        private readonly SqlDialect $dialect,
        private readonly int $blockBytes = 262144,
    ) {}

    /**
     * @return \Generator<int, SqlStatement>
     *
     * @throws ImportFailedException
     */
    public function statements(): \Generator
    {
        $file = @fopen($this->path, 'rb');

        if ($file === false) {
            throw new ImportFailedException('file_missing', 'The uploaded file could not be read.');
        }

        try {
            yield from $this->read($file);
        } finally {
            fclose($file);
        }
    }

    public function bytesRead(): int
    {
        return $this->bytesRead;
    }

    /**
     * @param  resource  $file
     * @return \Generator<int, SqlStatement>
     *
     * @throws ImportFailedException
     */
    private function read($file): \Generator
    {
        $splitter = new SqlSplitter($this->dialect);
        $buffer = '';
        $delimiter = ';';
        $line = 0;      // lines before the buffer
        $column = 0;    // UTF-16 units of the buffer's first line before the buffer
        $want = $this->blockBytes;
        $this->bytesRead = 0;
        $first = true;

        while (true) {
            $block = $this->more($file, $want);
            $ended = $block === '';

            if ($first && ! $ended) {
                $first = false;

                if (str_starts_with($block, "\xEF\xBB\xBF")) {
                    $block = substr($block, 3);
                }
            }

            $buffer .= $block;

            ['statements' => $statements, 'consumed' => $consumed, 'delimiter' => $delimiter] = $splitter->splitPart($buffer, $delimiter, $ended);

            foreach ($statements as $statement) {
                $statement = self::moved($statement, $line, $column);

                if (strlen($statement->sql) > ImportLimits::MAX_ROW_BYTES) {
                    self::tooLarge($statement->startLine);
                }

                yield $statement;
            }

            if ($ended) {
                return;
            }

            if ($consumed > 0) {
                $taken = substr($buffer, 0, $consumed);
                $buffer = substr($buffer, $consumed);
                $breaks = substr_count($taken, "\n");
                $tail = $breaks > 0 ? substr($taken, (int) strrpos($taken, "\n") + 1) : $taken;
                $column = ($breaks > 0 ? 0 : $column) + self::units($tail);
                $line += $breaks;
                $want = $this->blockBytes;
            } elseif (strlen($buffer) >= $want) {
                $want *= 2; // no statement ends in it: read more at once
            }

            if (strlen($buffer) > ImportLimits::MAX_ROW_BYTES && strlen(ltrim($buffer)) > ImportLimits::MAX_ROW_BYTES) {
                self::tooLarge($line + 1 + substr_count(substr($buffer, 0, strlen($buffer) - strlen(ltrim($buffer))), "\n"));
            }
        }
    }

    /**
     * @throws ImportFailedException
     */
    private static function tooLarge(int $line): never
    {
        throw new ImportFailedException('statement_too_large', sprintf('The statement starting on line %d is larger than %d MB, the most one statement may have.', $line, ImportLimits::MAX_ROW_BYTES / 1048576));
    }

    /**
     * @param  resource  $file
     */
    private function more($file, int $bytes): string
    {
        $block = '';

        while (strlen($block) < $bytes && ! feof($file)) {
            $read = fread($file, max(1, $bytes - strlen($block)));

            if ($read === false || $read === '') {
                break;
            }

            $block .= $read;
        }

        $this->bytesRead += strlen($block);

        return $block;
    }

    /**
     * A statement of the buffer, placed in the file.
     *
     * @param  int  $column  Added on the buffer's first line.
     */
    private static function moved(SqlStatement $statement, int $line, int $column): SqlStatement
    {
        return new SqlStatement(
            $statement->sql,
            $statement->startLine + $line,
            $statement->startColumn + ($statement->startLine === 1 ? $column : 0),
            $statement->endLine + $line,
            $statement->endColumn + ($statement->endLine === 1 ? $column : 0),
        );
    }

    private static function units(string $text): int
    {
        $astral = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text);

        return mb_strlen($text, 'UTF-8') + (is_int($astral) ? $astral : 0);
    }
}
