<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\Pdo\PdoValueConverter;
use PHPUnit\Framework\TestCase;

final class SafeIntegerTest extends TestCase
{
    public function test_integers_a_browser_can_hold_stay_integers(): void
    {
        $values = new PdoValueConverter;

        $this->assertSame(9007199254740991, $values->convert(9007199254740991));
        $this->assertSame(-9007199254740991, $values->convert(-9007199254740991));
        $this->assertSame(42, $values->convert(42));
    }

    public function test_integers_beyond_two_to_the_53_become_text(): void
    {
        $values = new PdoValueConverter;

        $this->assertSame('9007199254740992', $values->convert(9007199254740992));
        $this->assertSame('-9007199254740993', $values->convert(-9007199254740993));
        $this->assertSame('1237205476141072385', $values->convert(1237205476141072385));
    }
}
