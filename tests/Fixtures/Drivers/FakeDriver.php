<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\TableDataRequest;
use App\Enums\DatabaseObjectType;
use App\Enums\DriverFeature;
use App\Exceptions\Database\NotConnectedException;
use Throwable;

/**
 * In-memory test double for DatabaseConnectionManager tests. Performs no I/O.
 * Behaviour is controlled and observed through static state (reset() in setUp).
 */
abstract class FakeDriver implements DatabaseDriverInterface
{
    /** @var list<string> */
    public static array $log = [];

    public static ?Throwable $failConnectWith = null;

    public static bool $pingResult = true;

    public static ?ConnectionConfig $lastConfig = null;

    private bool $connected = false;

    public static function reset(): void
    {
        self::$log = [];
        self::$failConnectWith = null;
        self::$pingResult = true;
        self::$lastConfig = null;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([DriverFeature::Transactions]);
    }

    public function connect(ConnectionConfig $config): void
    {
        self::$log[] = 'connect:'.($config->database ?? '');
        self::$lastConfig = $config;

        if (self::$failConnectWith !== null) {
            throw self::$failConnectWith;
        }

        $this->connected = true;
    }

    public function disconnect(): void
    {
        if ($this->connected) {
            self::$log[] = 'disconnect';
        }

        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function ping(): bool
    {
        self::$log[] = 'ping';

        return $this->connected && self::$pingResult;
    }

    public function testConnection(): ConnectionTestResult
    {
        $this->ensureConnected();

        return ConnectionTestResult::succeeded('fake-1.0');
    }

    public function serverVersion(): ?string
    {
        $this->ensureConnected();

        return 'fake-1.0';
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

    public function getColumns(TableReference $table): array
    {
        return [];
    }

    public function getIndexes(TableReference $table): array
    {
        return [];
    }

    public function getForeignKeys(TableReference $table): array
    {
        return [];
    }

    public function getRoutines(string $database, ?string $schema = null): array
    {
        return [];
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        return [];
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        return null;
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        return null;
    }

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $this->ensureConnected();

        return QueryResult::affected(0, 0.0);
    }

    public function getTableData(TableReference $table, TableDataRequest $request, ?QueryOptions $options = null): QueryResult
    {
        $this->ensureConnected();

        return new QueryResult([], [], 0.0);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function ensureConnected(): void
    {
        if (! $this->connected) {
            throw new NotConnectedException('Not connected.');
        }
    }
}
