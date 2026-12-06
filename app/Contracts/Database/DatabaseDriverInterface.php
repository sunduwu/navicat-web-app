<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Enums\DatabaseType;
use App\Exceptions\Database\DatabaseDriverException;

/**
 * Common contract every database engine driver implements (CLAUDE.md §3).
 *
 * Drivers encapsulate ALL engine-specific behaviour: connection handling, metadata
 * queries, SQL dialect and type conversion. Controllers and services must only talk
 * to this interface, never to PDO or an engine directly.
 *
 * Implementations are NOT shared between requests or users: the DriverRegistry
 * builds a fresh instance per connection.
 *
 * All methods throw DatabaseDriverException (or a subclass) on engine errors so that
 * callers can handle failures uniformly and never leak raw driver messages that might
 * contain credentials.
 */
interface DatabaseDriverInterface
{
    public function type(): DatabaseType;

    /**
     * @param  array<string, mixed>  $config  Decrypted connection settings (host, port, credentials, ssl, timeouts…).
     *
     * @throws DatabaseDriverException
     */
    public function connect(array $config): mixed;

    public function disconnect(): void;

    public function isConnected(): bool;

    /**
     * @return array{success: bool, message: string, server_version?: string|null, latency_ms?: float}
     *
     * @throws DatabaseDriverException
     */
    public function testConnection(): array;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function getDatabases(): array;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function getSchemas(string $database): array;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function getTables(string $database, ?string $schema = null): array;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function getColumns(string $table, ?string $schema = null): array;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function getIndexes(string $table): array;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    public function getForeignKeys(string $table): array;

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return array<string, mixed>
     *
     * @throws DatabaseDriverException
     */
    public function executeQuery(string $sql, array $bindings = []): array;

    /**
     * @param  array<string, mixed>  $options  Pagination, sorting and filtering options.
     * @return array<string, mixed>
     *
     * @throws DatabaseDriverException
     */
    public function getTableData(string $table, array $options = []): array;
}
