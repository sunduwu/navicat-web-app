<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Services\Import\Readers\XmlReader;

class XmlReaderTest extends ReaderTestCase
{
    public function test_the_form_of_the_exports(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<rows xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" name="t">'."\n"
            .'  <row><field name="a b">x &lt; &#13;'."\n".'é</field><field name="n" xsi:nil="true"/><field name="e"></field><field name="bin" encoding="base64">AP8=</field></row>'."\n</rows>\n";

        $records = $this->records(new XmlReader, $xml);
        $this->assertSame(['a b', 'n', 'e', 'bin'], array_keys($records[0]->values));
        $this->assertSame([["x < \r\né", null, '', ['bytes' => "\x00\xFF"]]], $this->values(new XmlReader, $xml));
        $this->assertSame(1, $records[0]->position);
    }

    public function test_free_forms(): void
    {
        $xml = '<list><item id="7"><name>Ana</name><price currency="PHP">1<![CDATA[<5]]></price><none/></item><other id="8"/></list>';
        $records = $this->records(new XmlReader, $xml);

        $this->assertSame(['id' => '7', 'name' => 'Ana', 'price.currency' => 'PHP', 'price' => '1<5', 'none' => ''], $records[0]->values);
        $this->assertSame(['id' => '8'], $records[1]->values);
    }

    public function test_bad_rows(): void
    {
        $records = $this->records(new XmlReader, '<r><i><a><b>1</b></a></i><i>text</i><i><a>1</a><a>2</a></i><i><field name="x" encoding="base64">*</field></i><i><a>1</a></i></r>');

        $this->assertCount(5, $records);
        $this->assertSame([true, true, true, true, false], array_map(static fn ($record) => $record->error !== null, $records));
        $this->assertSame(5, $records[4]->position);
    }

    public function test_a_document_type_is_refused(): void
    {
        $secret = $this->file('local_secret');
        $uri = 'file:///'.str_replace('\\', '/', $secret);

        foreach (["<!DOCTYPE r [<!ENTITY x SYSTEM \"$uri\">]><r><i><a>&x;</a></i></r>", "<!DOCTYPE r SYSTEM \"$uri\"><r/>", '<!DOCTYPE r [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;&a;">]><r><i><a>&b;</a></i></r>'] as $xml) {
            $exception = $this->failure(new XmlReader, $xml);
            $this->assertSame('invalid_file', $exception->errorCode);
            $this->assertStringContainsString('DOCTYPE', $exception->getMessage());
        }
    }

    public function test_broken_files_are_refused(): void
    {
        $this->assertStringContainsString('line 2', $this->failure(new XmlReader, "<r><i><a>1</a></i>\n<i></b></r>")->getMessage());
        $this->assertSame('invalid_file', $this->failure(new XmlReader, 'id,name')->errorCode);
        $this->assertSame('empty_file', $this->failure(new XmlReader, '')->errorCode);
        $this->assertSame([], $this->records(new XmlReader, '<r/>'));
    }

    public function test_memory_stays_flat(): void
    {
        $this->assertMemoryStaysFlat(new XmlReader, $this->bigFile(static fn (int $i): string => "<i><a>$i</a><b>".str_repeat('x', 100).'</b></i>', '<r>', '</r>'), 200000);
    }
}
