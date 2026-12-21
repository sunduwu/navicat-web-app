<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Drivers\Oracle\OracleConnectDescriptor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OracleConnectDescriptorTest extends TestCase
{
    public function test_builds_a_service_descriptor(): void
    {
        $this->assertSame(
            '(DESCRIPTION=(CONNECT_TIMEOUT=5)(TRANSPORT_CONNECT_TIMEOUT=5)(RETRY_COUNT=0)(ADDRESS=(PROTOCOL=TCP)(HOST=10.0.0.5)(PORT=1521))(CONNECT_DATA=(SERVICE_NAME=ORCLPDB1)))',
            OracleConnectDescriptor::build('10.0.0.5', 1521, 'ORCLPDB1', false, 5),
        );
    }

    public function test_builds_a_sid_descriptor(): void
    {
        $this->assertStringEndsWith('(CONNECT_DATA=(SID=ORCL)))', OracleConnectDescriptor::build('db.internal', 1522, 'ORCL', true, 10));
    }

    public function test_ipv6_hosts_are_accepted(): void
    {
        $this->assertStringContainsString('(HOST=::1)', OracleConnectDescriptor::build('::1', 1521, 'X', false, 5));
        $this->assertStringContainsString('(HOST=fd00::5)', OracleConnectDescriptor::build('fd00::5', 1521, 'X', false, 5));
    }

    public function test_the_dsn_names_the_descriptor_and_utf8(): void
    {
        $this->assertSame('oci:dbname=(DESCRIPTION=x);charset=AL32UTF8', OracleConnectDescriptor::dsn('(DESCRIPTION=x)'));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function hostile(): iterable
    {
        foreach (['ORCL)(ADDRESS=(HOST=x)', 'a b', 'a=b', '"a"', "'a'", "a\nb", '', str_repeat('A', 129), 'x (SOURCE_ROUTE=yes)'] as $index => $name) {
            yield 'name '.$index => ['10.0.0.5', 1521, $name];
        }

        foreach (['h)(x', 'h=1', 'h h', '-o', '', 'h(', "h\n"] as $index => $host) {
            yield 'host '.$index => [$host, 1521, 'ORCL'];
        }

        yield 'port 0' => ['10.0.0.5', 0, 'ORCL'];
        yield 'port 65536' => ['10.0.0.5', 65536, 'ORCL'];
    }

    #[DataProvider('hostile')]
    public function test_hostile_values_are_refused(string $host, int $port, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        OracleConnectDescriptor::build($host, $port, $name, false, 5);
    }
}
