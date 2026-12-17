<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Services\Import\Readers\JsonReader;

class JsonReaderTest extends ReaderTestCase
{
    public function test_numbers_are_kept_as_written(): void
    {
        $records = $this->records(new JsonReader, '[ {"a": 12345678901234567890, "b": 1.10, "c": -1e5, "d": true, "e": null, "f": "1.10"} ,'."\n".' {"a":0} ]');

        $this->assertSame(['a' => '12345678901234567890', 'b' => '1.10', 'c' => '-1e5', 'd' => true, 'e' => null, 'f' => '1.10'], $records[0]->values);
        $this->assertSame(['a' => '0'], $records[1]->values);
        $this->assertSame([1, 2], [$records[0]->position, $records[1]->position]);
    }

    public function test_strings_and_nested_values(): void
    {
        $this->assertSame(
            [["q\"\\/\n é😀 {[", '{"x": [1.0, "}"]}', '[]']],
            $this->values(new JsonReader, '[{"a":"q\"\\\\\/\n \u00e9\ud83d\ude00 {[","b":{"x": [1.0, "}"]},"c":[]}]'),
        );
    }

    public function test_one_object_per_line(): void
    {
        $records = $this->records(new JsonReader, "{\"a\":1}\r\n\n{\"a\":}\n{\"a\":1} x\n{\"a\":2}");

        $this->assertSame([1, 3, 4, 5], array_map(static fn ($record) => $record->position, $records));
        $this->assertSame(['a' => '1'], $records[0]->values);
        $this->assertNotNull($records[1]->error);
        $this->assertNotNull($records[2]->error);
        $this->assertSame(['a' => '2'], $records[3]->values);
    }

    public function test_a_repeated_key_is_a_bad_row(): void
    {
        $records = $this->records(new JsonReader, '[{"a":1,"a":2},{"a":3}]');

        $this->assertStringContainsString('“a”', (string) $records[0]->error);
        $this->assertNull($records[1]->error);
    }

    public function test_invalid_text_is_a_bad_row(): void
    {
        $this->assertSame('The row is not valid UTF-8 text.', $this->records(new JsonReader, "[{\"a\":\"x\xFF\"}]")[0]->error);
    }

    public function test_broken_files_are_refused(): void
    {
        foreach (['[{"a":1},{"a":}]', '[{"a":1}', '[{"a":1},]', '[{"a":1} {"a":2}]', '[1,2]', '[{"a":1}] x', "{\n\"a\": 1\n}", '"text"', '[{"a":01}]', '[{"a":"x'] as $json) {
            $this->assertSame('invalid_file', $this->failure(new JsonReader, $json)->errorCode, $json);
        }

        $this->assertStringContainsString('line 3', $this->failure(new JsonReader, "[\n{\"a\":1},\n{\"a\" 2}]")->getMessage());
        $this->assertSame('empty_file', $this->failure(new JsonReader, " \n")->errorCode);
        $this->assertSame([], $this->records(new JsonReader, '[]'));
    }

    public function test_blocks_may_end_anywhere(): void
    {
        foreach (['[{"a":"x\"}é","b":{"c":[1]}} , {"a":-1.5}]'."\n", "{\"a\":\"x\\\\\"}\r\n{\"a\":2}\r\n"] as $json) {
            $expected = $this->values(new JsonReader, $json);

            for ($block = 1; $block <= strlen($json); $block++) {
                $this->assertSame($expected, $this->values(new JsonReader($block), $json), "block $block");
            }
        }
    }

    public function test_memory_stays_flat(): void
    {
        $line = static fn (int $i): string => ($i === 1 ? '' : ',')."\n{\"id\":$i,\"name\":\"".str_repeat('x', 100).'"}';
        $this->assertMemoryStaysFlat(new JsonReader, $this->bigFile($line, '[', ']'), 200000);
    }
}
