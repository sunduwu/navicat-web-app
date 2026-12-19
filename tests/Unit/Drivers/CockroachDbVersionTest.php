<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\CockroachDB\CockroachDbDriver;
use App\Exceptions\Database\ConnectionFailedException;
use PHPUnit\Framework\TestCase;

class CockroachDbVersionTest extends TestCase
{
    public function test_versions_before_24_1_are_refused(): void
    {
        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('CockroachDB 24.1 or later is required; this server is v23.2.4.');

        CockroachDbDriver::requireSupportedVersion('CockroachDB CCL v23.2.4 (x86_64-pc-linux-gnu, built 2024/04/01)');
    }

    public function test_supported_versions_pass(): void
    {
        CockroachDbDriver::requireSupportedVersion('CockroachDB CCL v24.1.0 (x86_64-pc-linux-gnu)');
        CockroachDbDriver::requireSupportedVersion('CockroachDB CCL v26.4.3 (x86_64-pc-windows-gnu)');
        $this->expectNotToPerformAssertions();
    }

    public function test_an_unreadable_version_is_refused(): void
    {
        $this->expectException(ConnectionFailedException::class);

        CockroachDbDriver::requireSupportedVersion('something else');
    }
}
