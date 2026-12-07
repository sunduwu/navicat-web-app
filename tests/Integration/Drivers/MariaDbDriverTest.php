<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Drivers\MariaDB\MariaDbDriver;
use App\Enums\DatabaseType;

/**
 * MariaDbDriver against the MariaDB server configured as DB_IT_MARIADB_* (.env.testing).
 */
class MariaDbDriverTest extends MySqlFamilyIntegrationTestCase
{
    protected function makeDriver(): DatabaseDriverInterface
    {
        return new MariaDbDriver;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_MARIADB';
    }

    public function test_reports_the_mariadb_engine(): void
    {
        $this->assertSame(DatabaseType::MariaDB, $this->driver->type());
        $this->assertStringContainsStringIgnoringCase('mariadb', (string) $this->driver->serverVersion());
    }
}
