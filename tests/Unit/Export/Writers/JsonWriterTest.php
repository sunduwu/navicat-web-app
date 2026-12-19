<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\RawBytes;
use App\Services\Export\Writers\JsonWriter;

final class JsonWriterTest extends WriterTestCase
{
    private const ROW = [1, 1.5, '10.50', '12345678901234567890', null, true, "é/\"\n", 'x'];

    private const NAMES = ['i', 'f', 'd', 'big', 'n', 'b', 's', 's'];

    public function test_array_layout(): void
    {
        $json = $this->write(new JsonWriter, self::NAMES, [self::ROW, self::ROW]);
        $object = ['i' => 1, 'f' => 1.5, 'd' => '10.50', 'big' => '12345678901234567890', 'n' => null, 'b' => true, 's' => "é/\"\n", 's_2' => 'x'];

        $this->assertSame([$object, $object], json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"é/', $json);
        $this->assertSame([], json_decode($this->write(new JsonWriter, ['a'], []), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_lines_layout(): void
    {
        $this->assertSame("{\"a\":1}\n{\"a\":\"0x00\"}\n", $this->write(new JsonWriter(lines: true), ['a'], [[1], [new RawBytes("\0")]]));
    }

    public function test_integers_beyond_two_to_the_53_are_written_as_text(): void
    {
        $this->assertSame("{\"a\":9007199254740991,\"b\":\"9007199254740993\",\"c\":\"-1237205476141072385\"}\n", $this->write(new JsonWriter(lines: true), ['a', 'b', 'c'], [[9007199254740991, 9007199254740993, -1237205476141072385]]));
    }

    public function test_numeric_names_and_special_floats(): void
    {
        $this->assertSame("{\"0\":\"INF\",\"1\":2.0}\n", $this->write(new JsonWriter(lines: true), ['0', '1'], [[INF, 2.0]]));
    }
}
