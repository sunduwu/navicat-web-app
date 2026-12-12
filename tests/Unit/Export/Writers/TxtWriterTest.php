<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Services\Export\Writers\TxtWriter;

final class TxtWriterTest extends WriterTestCase
{
    public function test_escapes_separators_and_null(): void
    {
        $this->assertSame(
            "a\tb\nx\\ty\\\\z\\n\\r\t\\N\n\\\\N\t\n",
            $this->write(new TxtWriter, ['a', 'b'], [["x\ty\\z\n\r", null], ['\N', '']]),
        );
        $this->assertSame("1\n", $this->write(new TxtWriter(header: false), ['a'], [[1]]));
    }
}
