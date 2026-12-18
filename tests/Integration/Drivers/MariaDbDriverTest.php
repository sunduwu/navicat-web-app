<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Drivers\MariaDB\MariaDbDriver;
use App\Enums\DatabaseType;
use App\Enums\SslMode;

/**
 * MariaDbDriver against the MariaDB server configured as DB_IT_MARIADB_* (.env.testing).
 */
class MariaDbDriverTest extends MySqlFamilyIntegrationTestCase
{
    use TlsIntegration;

    protected function tlsEnvName(): string
    {
        return 'MARIADB';
    }

    public function test_tls_client_certificate_is_sent(): void
    {
        $user = $this->env('DB_IT_TLS_MARIADB_X509_USERNAME');

        if ($user === null || $user === '') {
            $this->markTestSkipped('DB_IT_TLS_MARIADB_X509_USERNAME (an account with REQUIRE X509) is not set.');
        }

        $this->assertTrue($this->tlsConnect($this->tlsConfig(SslMode::VerifyFull, ['ca' => 'ca.pem', 'cert' => 'client.pem', 'key' => 'client.key'], username: $user))->encrypted);
        $this->assertTlsRefused($this->tlsConfig(SslMode::VerifyFull, ['ca' => 'ca.pem'], username: $user));
    }

    public function test_tls_prefer_falls_back_to_plain_text_on_a_server_without_tls(): void
    {
        $this->assertFalse($this->tlsConnect($this->serverConfig(null, ['ssl' => SslMode::Prefer]))->encrypted);
    }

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
