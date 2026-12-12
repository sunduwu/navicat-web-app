<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\RawBytes;
use App\Services\Export\Writers\XmlWriter;
use SimpleXMLElement;

final class XmlWriterTest extends WriterTestCase
{
    public function test_values_read_back(): void
    {
        $text = " &<>\"'é]]>\n\r ";
        $xml = new SimpleXMLElement($this->write(new XmlWriter, ['a "b"', 'n', 'c', 'e', 'bin'], [[$text, null, "x\x01y", '', new RawBytes("\xFF\x00")]]));
        $fields = $xml->row[0]->field;

        $this->assertSame('a "b"', (string) $fields[0]['name']);
        $this->assertSame($text, (string) $fields[0]);
        $this->assertSame('true', (string) $fields[1]->attributes('http://www.w3.org/2001/XMLSchema-instance')['nil']);
        $this->assertSame('base64', (string) $fields[2]['encoding']);
        $this->assertSame("x\x01y", base64_decode((string) $fields[2], true));
        $this->assertSame('', (string) $fields[3]);
        $this->assertNull($fields[3]->attributes('http://www.w3.org/2001/XMLSchema-instance')['nil']);
        $this->assertSame("\xFF\x00", base64_decode((string) $fields[4], true));
    }

    public function test_no_rows_is_still_a_document(): void
    {
        $this->assertCount(0, (new SimpleXMLElement($this->write(new XmlWriter, ['a'], [])))->row);
    }
}
