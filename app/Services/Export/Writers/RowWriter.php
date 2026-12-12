<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Exceptions\Export\ExportFailedException;

/**
 * Writes rows to one file, row by row. Knows nothing about databases.
 *
 * A value is written whole or the export fails: what a format cannot hold is never cut
 * silently. Losses the format allows (a character missing from an encoding) are counted
 * in warnings().
 */
interface RowWriter
{
    /**
     * @throws ExportFailedException
     */
    public function open(string $path): void;

    /**
     * @param  list<ExportColumn>  $columns
     *
     * @throws ExportFailedException
     */
    public function startTable(string $name, array $columns): void;

    /**
     * @param  list<bool|int|float|string|RawBytes|null>  $cells
     *
     * @throws ExportFailedException
     */
    public function row(array $cells): void;

    /**
     * @throws ExportFailedException
     */
    public function endTable(): void;

    /**
     * @throws ExportFailedException
     */
    public function close(): void;

    /**
     * Let go of the file after a failure. Never throws.
     */
    public function abort(): void;

    /**
     * Bytes of the file so far (an estimate while a format still buffers).
     */
    public function bytesWritten(): int;

    /**
     * @return list<string>
     */
    public function warnings(): array;
}
