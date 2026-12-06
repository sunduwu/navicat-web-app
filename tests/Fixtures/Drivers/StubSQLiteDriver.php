<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Enums\DatabaseType;
use LogicException;

/**
 * Test double used only to exercise DriverRegistry wiring. It performs no I/O.
 */
class StubSQLiteDriver implements DatabaseDriverInterface
{
    public function type(): DatabaseType
    {
        return DatabaseType::SQLite;
    }

    public function connect(array $config): mixed
    {
        throw new LogicException('Stub');
    }

    public function disconnect(): void {}

    public function isConnected(): bool
    {
        return false;
    }

    public function testConnection(): array
    {
        throw new LogicException('Stub');
    }

    public function getDatabases(): array
    {
        return [];
    }

    public function getSchemas(string $database): array
    {
        return [];
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        return [];
    }

    public function getColumns(string $table, ?string $schema = null): array
    {
        return [];
    }

    public function getIndexes(string $table): array
    {
        return [];
    }

    public function getForeignKeys(string $table): array
    {
        return [];
    }

    public function executeQuery(string $sql, array $bindings = []): array
    {
        throw new LogicException('Stub');
    }

    public function getTableData(string $table, array $options = []): array
    {
        throw new LogicException('Stub');
    }
}
