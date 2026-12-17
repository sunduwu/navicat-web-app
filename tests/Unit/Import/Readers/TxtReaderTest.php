<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Services\Import\Readers\TxtReader;

class TxtReaderTest extends ReaderTestCase
{
    public function test_escapes_and_null(): void
    {
        $this->assertSame([["a\tb\nc\rd\\", null, '', '\N']], $this->values(new TxtReader, "a\tb\tc\td\na\\tb\\nc\\rd\\\\\t\\N\t\t\\\\N\n"));
    }

    public function test_bad_rows(): void
    {
        $records = $this->records(new TxtReader, "a\tb\n1\t\\x\n1\n1\t2\\\n1\t2\r\n");

        $this->assertSame([2, 3, 4, 5], array_map(static fn ($record) => $record->position, $records));
        $this->assertStringContainsString('\x', (string) $records[0]->error);
        $this->assertSame('The row has 1 field, but the file has 2 columns.', $records[1]->error);
        $this->assertNotNull($records[2]->error);
        $this->assertSame(['a' => '1', 'b' => '2'], $records[3]->values);
    }

    public function test_an_empty_line_is_a_row_only_when_there_is_one_column(): void
    {
        $this->assertSame([['x'], [''], ['y']], $this->values(new TxtReader, "a\nx\n\ny\n"));
        $this->assertSame([['1', '2']], $this->values(new TxtReader, "a\tb\n\n1\t2\n\n"));
        $this->assertSame([['1', '2']], $this->values(new TxtReader(header: false), "1\t2\n"));
    }

    public function test_memory_stays_flat(): void
    {
        $this->assertMemoryStaysFlat(new TxtReader, $this->bigFile(static fn (int $i): string => "$i\tname\\t$i\t".str_repeat('x', 100)."\n", "a\tb\tc\n"), 200000);
    }
}
