<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Data\Database\Export\RawBytes;
use App\Data\Import\ImportRecord;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Import\Readers\RecordReader;
use PHPUnit\Framework\TestCase;

abstract class ReaderTestCase extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    protected function file(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, $content);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @return list<ImportRecord>
     */
    protected function records(RecordReader $reader, string $content): array
    {
        $reader->open($this->file($content));

        try {
            return iterator_to_array($reader->records(), false);
        } finally {
            $reader->close();
        }
    }

    /**
     * @return list<list<mixed>> The values of each record; bytes as ['bytes' => …].
     */
    protected function values(RecordReader $reader, string $content): array
    {
        return array_map(function (ImportRecord $record): array {
            $this->assertNull($record->error);

            return array_map(static fn (mixed $value): mixed => $value instanceof RawBytes ? ['bytes' => $value->bytes] : $value, array_values($record->values));
        }, $this->records($reader, $content));
    }

    protected function failure(RecordReader $reader, string $content): ImportFailedException
    {
        try {
            $this->records($reader, $content);
        } catch (ImportFailedException $exception) {
            return $exception;
        }

        $this->fail('The file was accepted.');
    }

    protected function assertMemoryStaysFlat(RecordReader $reader, string $path, int $expected): void
    {
        $reader->open($path);
        $count = 0;
        $before = memory_get_usage();
        memory_reset_peak_usage();

        foreach ($reader->records() as $record) {
            $count++;
        }

        $reader->close();
        $this->assertSame($expected, $count);
        $this->assertLessThan(16 * 1048576, memory_get_peak_usage() - $before);
    }

    /**
     * @param  callable(int): string  $line
     */
    protected function bigFile(callable $line, string $head = '', string $tail = ''): string
    {
        $path = $this->file($head);
        $file = fopen($path, 'ab');
        $this->assertNotFalse($file);

        $text = '';

        for ($i = 1; $i <= 200000; $i++) {
            $text .= $line($i);

            if ($i % 5000 === 0) {
                fwrite($file, $text);
                $text = '';
            }
        }

        fwrite($file, $tail);
        fclose($file);

        return $path;
    }
}
