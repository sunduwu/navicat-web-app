<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Enums\ExportEncoding;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Import\Readers\TextInput;

class TextInputTest extends ReaderTestCase
{
    /**
     * @param  positive-int  $block
     */
    private function read(string $bytes, ExportEncoding $encoding, int $block = 262144): string
    {
        $input = new TextInput($this->file($bytes), $encoding, $block);
        $text = '';

        while (($part = $input->read()) !== null) {
            $text .= $part;
        }

        $this->assertSame(strlen($bytes), $input->bytesRead());
        $input->close();

        return $text;
    }

    public function test_the_byte_order_mark_is_dropped(): void
    {
        $this->assertSame('é', $this->read("\xEF\xBB\xBFé", ExportEncoding::Utf8));
        $this->assertSame('é', $this->read("\xEF\xBB\xBFé", ExportEncoding::Utf8Bom));
        $this->assertSame('é', $this->read("\xFF\xFE\xE9\x00", ExportEncoding::Utf16Le));
    }

    public function test_utf_16_characters_may_be_split_between_blocks(): void
    {
        $text = "a😀日é\r\n";
        $bytes = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        foreach ([1, 2, 3, 5, 7] as $block) {
            $this->assertSame($text, $this->read($bytes, ExportEncoding::Utf16Le, $block));
        }
    }

    public function test_windows_1252(): void
    {
        $this->assertSame('é€a', $this->read("\xE9\x80a", ExportEncoding::Windows1252));
    }

    public function test_what_cannot_be_decoded_becomes_an_invalid_byte(): void
    {
        $this->assertSame("a\xFFb", $this->read("a\x81b", ExportEncoding::Windows1252));
        $this->assertSame("a\xFFb", $this->read("a\x00\x00\xD8b\x00", ExportEncoding::Utf16Le));
        $this->assertSame("a\xFFb", $this->read("a\x00\x00\xDCb\x00", ExportEncoding::Utf16Le));
        $this->assertSame("a\xFF", $this->read("a\x00b", ExportEncoding::Utf16Le));
    }

    public function test_a_utf_16_file_read_as_utf_8_is_explained(): void
    {
        $this->expectException(ImportFailedException::class);
        $this->expectExceptionMessage('UTF-16');
        $this->read("\xFF\xFEa\x00", ExportEncoding::Utf8);
    }
}
