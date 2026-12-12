<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Services\Export\Writers\RowWriter;
use PHPUnit\Framework\TestCase;

abstract class WriterTestCase extends TestCase
{
    protected string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = (string) tempnam(sys_get_temp_dir(), 'dbs_export_');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    /**
     * @param  list<ExportColumn|string>  $columns
     * @param  list<list<bool|int|float|string|RawBytes|null>>  $rows
     */
    protected function write(RowWriter $writer, array $columns, array $rows): string
    {
        $writer->open($this->path);
        $writer->startTable('t', array_map(static fn (ExportColumn|string $column): ExportColumn => is_string($column) ? new ExportColumn($column) : $column, $columns));

        foreach ($rows as $row) {
            $writer->row($row);
        }

        $writer->endTable();
        $writer->close();
        $bytes = (string) file_get_contents($this->path);
        $this->assertSame(strlen($bytes), $writer->bytesWritten());

        return $bytes;
    }
}
