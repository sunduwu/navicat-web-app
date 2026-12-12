<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\RawBytes;
use App\Services\Export\Writers\ValueText;
use PHPUnit\Framework\TestCase;

final class ValueTextTest extends TestCase
{
    public function test_values_keep_every_digit(): void
    {
        $this->assertSame('0.1', ValueText::of(0.1));
        $this->assertSame('1.0e+25', ValueText::of(1.0E+25));
        $this->assertSame('123456789.12345679', ValueText::of(123456789.12345679));
        $this->assertSame('00012', ValueText::of('00012'));
        $this->assertSame((string) PHP_INT_MAX, ValueText::of(PHP_INT_MAX));
        $this->assertSame(['true', 'false'], [ValueText::of(true), ValueText::of(false)]);
        $this->assertSame(['INF', '-INF', 'NAN'], [ValueText::of(INF), ValueText::of(-INF), ValueText::of(NAN)]);
        $this->assertSame('0x00FF', ValueText::hex(new RawBytes("\x00\xFF")));
    }

    public function test_duplicate_names_get_a_free_suffix(): void
    {
        $this->assertSame(['a', 'a_3', 'a_2', 'b'], ValueText::uniqueNames(['a', 'a', 'a_2', 'b']));
        $this->assertSame(['1', '1_2'], ValueText::uniqueNames(['1', '1']));
    }
}
