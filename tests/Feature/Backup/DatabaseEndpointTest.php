<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Contracts\System\ExtensionInspector;
use App\Data\Database\Connection\ConnectionConfig;
use App\Enums\DatabaseType;
use App\Exceptions\Database\DatabaseDriverException;
use App\Services\Database\DatabaseConnectionManager;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

class DatabaseEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
    }

    public function test_endpoint_applies_the_connection_policy(): void
    {
        $config = new ConnectionConfig(id: 'profile:1', type: DatabaseType::PostgreSQL, host: '169.254.169.254', port: 5432, username: 'u');
        $manager = $this->app->make(DatabaseConnectionManager::class);

        $viaConnection = null;
        try {
            $manager->connection($config);
        } catch (DatabaseDriverException $exception) {
            $viaConnection = $exception;
        }
        $this->assertNotNull($viaConnection);

        try {
            $manager->endpoint($config);
            $this->fail('Expected the policy to refuse the endpoint.');
        } catch (DatabaseDriverException $exception) {
            $this->assertSame($viaConnection->errorCode(), $exception->errorCode());
            $this->assertSame($viaConnection->getMessage(), $exception->getMessage());
        }
    }

    public function test_endpoint_returns_host_and_port(): void
    {
        $config = new ConnectionConfig(id: 'profile:1', type: DatabaseType::PostgreSQL, host: '127.0.0.1', port: 5432, username: 'u');

        $endpoint = $this->app->make(DatabaseConnectionManager::class)->endpoint($config);

        $this->assertSame('127.0.0.1', $endpoint->host);
        $this->assertSame(5432, $endpoint->port);
        $this->assertSame(DatabaseType::PostgreSQL, $endpoint->config->type);
        $endpoint->release();
        $endpoint->release();
    }

    public function test_file_engines_have_no_endpoint(): void
    {
        $this->expectException(DatabaseDriverException::class);

        $this->app->make(DatabaseConnectionManager::class)->endpoint(new ConnectionConfig(id: 'profile:1', type: DatabaseType::SQLite, filePath: 'x.sqlite'));
    }
}
