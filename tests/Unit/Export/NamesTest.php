<?php

declare(strict_types=1);

namespace Tests\Unit\Export;

use App\Services\Export\FileNames;
use App\Services\Export\SheetNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NamesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fileNames(): iterable
    {
        yield 'plain' => ['orders', 'orders'];
        yield 'non-ASCII and spaces' => ['año 日本', 'año 日本'];
        yield 'path' => ['../../etc/passwd', '_.._etc_passwd'];
        yield 'separators' => ['a/b\\c:d*e?f"g<h>i|j', 'a_b_c_d_e_f_g_h_i_j'];
        yield 'control characters' => ["a\r\nb\0c", 'a_b_c'];
        yield 'reserved on Windows' => ['CON', '_CON'];
        yield 'reserved with extension' => ['nul.csv', '_nul.csv'];
        yield 'empty' => ['', 'export'];
        yield 'dots' => ['...', 'export'];
        yield 'trailing dots and spaces' => ['a. . ', 'a'];
    }

    #[DataProvider('fileNames')]
    public function test_file_names_are_safe(string $name, string $expected): void
    {
        $this->assertSame($expected, FileNames::safe($name));
    }

    public function test_long_file_names_are_cut_between_characters(): void
    {
        $this->assertSame(str_repeat('é', 100), FileNames::safe(str_repeat('é', 300)));
    }

    public function test_file_names_are_distinct_whatever_the_case(): void
    {
        $this->assertSame(['a_b', 'a_b (2)', 'A_B (3)', 'a_b (2) (2)'], FileNames::unique(['a/b', 'a_b', 'A_B', 'a_b (2)']));

        $long = str_repeat('x', 100);
        $names = FileNames::unique([$long, $long]);
        $this->assertNotSame($names[0], $names[1]);
        $this->assertLessThanOrEqual(100, mb_strlen($names[1]));
    }

    public function test_sheet_names(): void
    {
        $this->assertSame('a_b_c_d_e_f_g', SheetNames::safe('a[b]c:d*e?f/g'));
        $this->assertSame('Sheet', SheetNames::safe("''"));
        $this->assertSame('it\'s', SheetNames::safe("'it's'"));
        $this->assertSame(str_repeat('é', 31), SheetNames::safe(str_repeat('é', 40)));
        $this->assertSame(str_repeat('x', 27).' (2)', SheetNames::numbered(str_repeat('x', 40), 2));
        $this->assertSame('t', SheetNames::numbered('t', 1));
    }
}
