<?php

declare(strict_types=1);

namespace Tests\Integration\Ssh;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Data\Database\Connection\SslConfig;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Exceptions\Database\SshTunnelException;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\Ssh\SshHostKeyScanner;
use App\Services\Database\Ssh\SshHostKeyTrust;
use App\Services\Database\Ssh\SshTunnelFactory;
use Illuminate\Validation\ValidationException;

/**
 * Real databases through a real SSH server (spec §4): the driver talks to the tunnel's
 * local end, the tunnel goes away with the connection. The databases are addressed as the
 * SSH server sees them (its own loopback).
 */
final class TunnelledConnectionsTest extends SshIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database-connections.ssh.allowed_ports' => [22, $this->sshPort()]]);
        $this->app->forgetInstance(ConnectionPolicy::class);
        $this->app->instance(SshTunnelFactory::class, $this->factory());
        $this->app->forgetInstance(DatabaseConnectionManager::class);
    }

    private function manager(): DatabaseConnectionManager
    {
        return $this->app->make(DatabaseConnectionManager::class);
    }

    private function database(string $prefix, DatabaseType $type, ?SshTunnelConfig $ssh, ?SslConfig $ssl = null, ?int $port = null): ConnectionConfig
    {
        if ($this->env($prefix.'_USERNAME') === null) {
            $this->markTestSkipped($prefix.'_USERNAME is not set in .env.testing.');
        }

        return new ConnectionConfig(
            id: 'it:ssh:'.$type->value,
            type: $type,
            host: $this->env($prefix.'_HOST') ?? '127.0.0.1',
            port: $port ?? (int) ($this->env($prefix.'_PORT') ?? $type->defaultPort()),
            username: $this->env($prefix.'_USERNAME'),
            password: $this->env($prefix.'_PASSWORD') ?? '',
            database: $type === DatabaseType::PostgreSQL ? 'postgres' : null,
            connectTimeoutSeconds: 5,
            ssl: $ssl ?? new SslConfig(SslMode::Prefer),
            ssh: $ssh,
        );
    }

    /**
     * @return list<int>
     */
    private function sshProcesses(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            exec('pgrep -x ssh', $lines);

            return array_map('intval', $lines);
        }

        exec('tasklist /FI "IMAGENAME eq ssh.exe" /FO CSV /NH 2>NUL', $lines);

        return array_values(array_filter(array_map(static fn (string $line): int => (int) (str_getcsv($line)[1] ?? 0), $lines)));
    }

    public function test_postgresql_through_the_tunnel(): void
    {
        $before = $this->sshProcesses();
        $manager = $this->manager();
        $driver = $manager->connection($this->database('DB_IT_PGSQL', DatabaseType::PostgreSQL, $this->withKey()));

        $this->assertContains('postgres', array_map(static fn ($database): string => $database->name, $driver->getDatabases()));
        $this->assertSame([[1]], $driver->executeQuery('SELECT 1')->rows);
        $this->assertSame([['127.0.0.1/32']], $driver->executeQuery("SELECT host(inet_client_addr()) || '/32'")->rows, 'the server sees the SSH server, not this application');

        $manager->disconnectAll();

        $this->assertSame($before, $this->sshProcesses(), 'the ssh process is gone after disconnectAll()');
        $this->assertSame([], glob($this->runtime.DIRECTORY_SEPARATOR.'start-*') ?: [], 'no key file is left');
    }

    public function test_mariadb_through_the_tunnel(): void
    {
        $manager = $this->manager();
        $driver = $manager->connection($this->database('DB_IT_MARIADB', DatabaseType::MariaDB, $this->withKey(encrypted: true)));

        $this->assertNotEmpty($driver->getDatabases());
        $this->assertSame([[1]], $driver->executeQuery('SELECT 1')->rows);

        $manager->disconnectAll();
    }

    public function test_two_databases_share_one_ssh_process(): void
    {
        $before = count($this->sshProcesses());
        $manager = $this->manager();
        $config = $this->database('DB_IT_PGSQL', DatabaseType::PostgreSQL, $this->withKey());

        $manager->connection($config);
        $manager->connection($config, 'template1');

        $this->assertCount($before + 1, $this->sshProcesses());
        $manager->disconnectAll();
    }

    public function test_a_test_connection_through_the_tunnel(): void
    {
        $result = $this->manager()->test($this->database('DB_IT_PGSQL', DatabaseType::PostgreSQL, $this->withKey()));

        $this->assertTrue($result->success, (string) $result->message);
    }

    public function test_a_database_port_closed_behind_the_tunnel_is_reported(): void
    {
        $result = $this->manager()->test($this->database('DB_IT_PGSQL', DatabaseType::PostgreSQL, $this->withKey(), port: $this->closedPort()));

        $this->assertFalse($result->success);
        $this->assertSame('ssh_forward_failed', $result->errorCode, (string) $result->message);
    }

    public function test_an_unverified_host_key_stops_before_connecting(): void
    {
        $ssh = $this->withKey()->withHostKey(null);

        try {
            $this->manager()->connection($this->database('DB_IT_PGSQL', DatabaseType::PostgreSQL, $ssh));
            $this->fail('Expected ssh_host_key_unverified.');
        } catch (SshTunnelException $exception) {
            $this->assertSame('ssh_host_key_unverified', $exception->errorCode());
        }
    }

    public function test_the_trust_flow_on_a_real_server(): void
    {
        $this->app->instance(SshHostKeyScanner::class, $this->scanner());
        $trust = $this->app->make(SshHostKeyTrust::class);
        $config = $this->database('DB_IT_PGSQL', DatabaseType::PostgreSQL, $this->withKey()->withHostKey(null));

        $shown = $trust->scan($config);
        $this->assertMatchesRegularExpression('/^SHA256:[A-Za-z0-9+\/]{43}$/', $shown->fingerprint);
        $this->assertSame('ssh-ed25519', $shown->algorithm);

        $confirmed = $trust->confirm($config, $shown->fingerprint);
        $result = $this->manager()->test($config->withSsh($config->ssh?->withHostKey($confirmed->keyLine)));
        $this->assertTrue($result->success, (string) $result->message);

        $this->expectException(ValidationException::class);
        $trust->confirm($config, 'SHA256:'.str_repeat('A', 43));
    }

    public function test_postgresql_verify_full_checks_the_database_name_through_the_tunnel(): void
    {
        $directory = $this->env('DB_IT_TLS_DIR');

        if ($directory === null || $this->env('DB_IT_TLS_PGSQL_USERNAME') === null || @fsockopen('127.0.0.1', (int) $this->env('DB_IT_TLS_PGSQL_PORT'), $code, $message, 1) === false) {
            $this->markTestSkipped('The TLS PostgreSQL test server (DB_IT_TLS_PGSQL_*) is not running.');
        }

        $ca = (string) file_get_contents($directory.DIRECTORY_SEPARATOR.'ca.pem');
        $config = $this->database('DB_IT_TLS_PGSQL', DatabaseType::PostgreSQL, $this->withKey(), new SslConfig(SslMode::VerifyFull, $ca));

        $this->assertTrue($this->manager()->test($config)->success, 'the certificate names "localhost", the host as given');
    }
}
