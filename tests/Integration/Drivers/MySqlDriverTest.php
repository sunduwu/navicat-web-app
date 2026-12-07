<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Drivers\MySQL\MySqlDriver;
use App\Enums\DatabaseType;

/**
 * MySqlDriver against the server configured as DB_IT_MYSQL_* (.env.testing).
 *
 * NOTE: in the current development environment this server is MariaDB 10.1 (XAMPP);
 * no Oracle MySQL 8 server is available. These tests therefore prove the MySQL wire
 * protocol path and the version-dependent fallbacks, not MySQL 8 specifics such as
 * max_execution_time or functional indexes. Point DB_IT_MYSQL_* at a MySQL 8 server
 * to verify those.
 */
class MySqlDriverTest extends MySqlFamilyIntegrationTestCase
{
    protected function makeDriver(): DatabaseDriverInterface
    {
        return new MySqlDriver;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_MYSQL';
    }

    public function test_reports_the_mysql_engine_type(): void
    {
        $this->assertSame(DatabaseType::MySQL, $this->driver->type());
        $this->assertNotEmpty($this->driver->serverVersion());
    }
}
