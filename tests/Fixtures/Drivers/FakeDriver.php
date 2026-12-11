<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\DatabaseInfo;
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

    /** @var array<string, QueryResult|Throwable> Scripted outcomes of executeQuery(), by exact SQL. */
    public static array $queryResults = [];

    /** @var list<array{sql: string, options: QueryOptions|null}> */
    public static array $executed = [];

    /** Simulated server-side transaction, opened by BEGIN and closed by COMMIT/ROLLBACK. */
    public static bool $transactionOpen = false;

    /** @var list<string> */
    public static array $cancelled = [];

    /** @var list<string> Names getDatabases() reports. */
    public static array $databases = [];

    private bool $connected = false;

    public static function reset(): void
    {
        self::$queryResults = [];
        self::$executed = [];
        self::$transactionOpen = false;
        self::$cancelled = [];
        self::$databases = [];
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
        return array_map(static fn (string $name): DatabaseInfo => new DatabaseInfo($name), self::$databases);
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
        self::$executed[] = ['sql' => $sql, 'options' => $options];

        $keyword = strtoupper(strtok(ltrim($sql), " \n;") ?: '');

        if ($keyword === 'BEGIN' && ($options === null || ! $options->readOnly)) {
            self::$transactionOpen = true;
        } elseif ($keyword === 'COMMIT' || $keyword === 'ROLLBACK') {
            self::$transactionOpen = false;
        }

        $outcome = self::$queryResults[$sql] ?? QueryResult::affected(0, 0.0);

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    public function inTransaction(): bool
    {
        $this->ensureConnected();

        return self::$transactionOpen;
    }

    public function rollBackTransaction(): void
    {
        self::$log[] = 'rollback';
        self::$transactionOpen = false;
    }

    public function sessionId(): ?string
    {
        $this->ensureConnected();

        return '4242';
    }

    public function cancelSession(string $sessionId): bool
    {
        $this->ensureConnected();
        self::$cancelled[] = $sessionId;

        return true;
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
