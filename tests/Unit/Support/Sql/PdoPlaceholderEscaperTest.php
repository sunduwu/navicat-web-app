<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Sql;

use App\Support\Sql\PdoPlaceholderEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PdoPlaceholderEscaperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statements(): iterable
    {
        yield 'nothing to escape is left alone' => ['SELECT $$it\'s$$, 1::int, a[1 : 2]', 'SELECT $$it\'s$$, 1::int, a[1 : 2]'];
        yield 'operator' => ["SELECT j ? 'k'", "SELECT j ?? 'k'"];
        yield 'operators with a second character' => ["SELECT j ?| a, j ?& a, j @? '$'", "SELECT j ??| a, j ??& a, j @?? '$'"];
        yield 'already escaped, as documented before' => ["SELECT j ?? 'k', j ??| a", "SELECT j ?? 'k', j ??| a"];
        yield 'slice' => ['SELECT a[lo:hi], a[1::int:2]', 'SELECT a[lo: hi], a[1::int: 2]'];
        yield 'quotes and comments' => [
            "SELECT 'a ? :b', \"c?:d\" /* ? :e */ -- ? :f\n, j ? 'k'",
            "SELECT 'a ? :b', \"c?:d\" /* ? :e */ -- ? :f\n, j ?? 'k'",
        ];
        yield 'nested comment' => ["SELECT 1 /* a /* b */ ? :c ' */", 'SELECT 1 /* a    b       c   */'];
        yield 'dollar quotes' => ["DO \$x\$ don't ? :a \\ ?? \$\$ \$x\$", "DO  E' don''t ? :a \\\\ ?? \$\$ '"];
        yield 'string that ends in a backslash' => ["SELECT 'C:\\', j ? 'k'", "SELECT  E'C:\\\\', j ?? 'k'"];
        yield 'escape string' => ["SELECT E'it\\'s ?', j ? 'k'", "SELECT E'it\\'s ?', j ?? 'k'"];
    }

    #[DataProvider('statements')]
    public function test_escapes_only_what_pdo_would_rewrite(string $sql, string $expected): void
    {
        $this->assertSame($expected, PdoPlaceholderEscaper::escape($sql));
    }

    public function test_long_text_is_read_whole(): void
    {
        $body = str_repeat("  -- don't? x := a[lo:hi]; $1 * / \n", 40_000);
        $quoted = str_replace("'", "''", $body);

        $this->assertSame("DO  E'".$quoted."'", PdoPlaceholderEscaper::escape('DO $$'.$body.'$$'));
        $this->assertSame("SELECT '".$quoted."' ?? 'k'", PdoPlaceholderEscaper::escape("SELECT '".$quoted."' ? 'k'"));
        $this->assertSame('/*'.$body.'*/ SELECT a ?? b', PdoPlaceholderEscaper::escape('/*'.$body.'*/ SELECT a ? b'));
        $this->assertSame("SELECT E'".$quoted."' ?? 'k'", PdoPlaceholderEscaper::escape("SELECT E'".$quoted."' ? 'k'"));
    }
}
