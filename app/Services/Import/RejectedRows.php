<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Data\Database\Export\ExportColumn;
use App\Data\Import\ImportRecord;
use App\Exceptions\Export\ExportFailedException;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Export\Writers\CsvWriter;

/**
 * The rows an import left out, as a CSV to correct and import again: the fields of the
 * file as they were read, then the reason. Formulas are not protected, so that the file
 * imports back as it is; an unquoted empty field is NULL, a quoted one empty text.
 */
final class RejectedRows
{
    private ?CsvWriter $writer = null;

    /**
     * @param  list<string>  $fields
     */
    public function __construct(private readonly string $path, private readonly array $fields) {}

    /**
     * @throws ImportFailedException
     */
    public function add(ImportRecord $record, string $reason): void
    {
        try {
            if ($this->writer === null) {
                $this->writer = new CsvWriter(protectFormulas: false);
                $this->writer->open($this->path);
                $this->writer->startTable('rejected', array_map(static fn (string $name): ExportColumn => new ExportColumn($name), [...$this->fields, 'import_error']));
            }

            $cells = [];

            foreach ($this->fields as $field) {
                $cells[] = $record->values[$field] ?? null;
            }

            $cells[] = $reason;
            $this->writer->row($cells);
        } catch (ExportFailedException $exception) {
            $this->abort();

            throw new ImportFailedException('disk_write_failed', 'The rejected rows could not be written. The server may be out of disk space.');
        }
    }

    public function written(): bool
    {
        return $this->writer !== null;
    }

    /**
     * @throws ImportFailedException
     */
    public function close(): void
    {
        try {
            $this->writer?->endTable();
            $this->writer?->close();
        } catch (ExportFailedException) {
            $this->abort();

            throw new ImportFailedException('disk_write_failed', 'The rejected rows could not be written. The server may be out of disk space.');
        }
    }

    /**
     * Remove what was written. Safe to call at any time.
     */
    public function abort(): void
    {
        $this->writer?->abort();
        $this->writer = null;
        @unlink($this->path);
    }
}
