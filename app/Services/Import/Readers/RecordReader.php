<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Import\ImportRecord;
use App\Exceptions\Import\ImportFailedException;

/**
 * Reads the records of one file format, one by one. Knows nothing about databases.
 */
interface RecordReader
{
    /**
     * @throws ImportFailedException when the file is not of this format
     */
    public function open(string $path): void;

    /**
     * The names known from the start of the file. Empty when they come with each record.
     *
     * @return list<string>
     */
    public function fields(): array;

    /**
     * @return iterable<ImportRecord>
     *
     * @throws ImportFailedException when the file is broken and the rest cannot be read
     */
    public function records(): iterable;

    /**
     * Bytes of the file read so far; 0 where the format cannot tell.
     */
    public function bytesRead(): int;

    /**
     * Safe to call at any time, also after an error.
     */
    public function close(): void;
}
