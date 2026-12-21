<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverFactory;
use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\System\ExtensionInspector;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\Connection\DatabaseEndpoint;
use App\Data\Database\Connection\TunnelEndpoint;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Query\QueryOptions;
use App\Events\Database\ConnectionClosed;
use App\Events\Database\ConnectionFailed;
use App\Events\Database\ConnectionOpened;
use App\Events\Database\ConnectionTested;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\DriverNotRegisteredException;
use App\Exceptions\Database\DriverUnavailableException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\SshTunnelException;
use App\Services\Database\Ssh\SshTunnel;
use App\Services\Database\Ssh\SshTunnelFactory;
use App\Support\Database\ErrorMessageSanitizer;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The single entry point for opening user database connections (CLAUDE.md §3).
 *
 * Responsibilities:
 * - validate settings: registered driver, supported options, timeouts clamped to limits;
 * - enforce ConnectionPolicy (SSRF / SQLite path rules) BEFORE any network I/O;
 * - build the engine driver through DriverRegistry;
 * - reuse open connections within the current request/job, keyed by connection id AND
 *   database (some engines cannot switch database inside a session);
 * - detect dead or idle connections (ping) and reconnect transparently;
 * - reopen when the saved settings changed (fingerprint);
 * - turn engine failures into user-safe DatabaseDriverExceptions;
 * - emit ConnectionOpened/Closed/Failed/Tested events (no secrets) for auditing.
 *
 * Pooling: PHP-FPM workers cannot share connections between requests, and persistent
 * PDO connections would leak session state (current database, SET options, open
 * transactions) between users, so connections live for one request or job. The
 * container binds this class as "scoped" and closes everything on termination.
 *
 * Authorization (may THIS user use connection X?) is NOT done here: callers pass a
 * ConnectionConfig only after a Policy has authorized the saved profile.
 */
final class DatabaseConnectionManager
{
    /**
     * @var array<string, array{driver: DatabaseDriverInterface, config: ConnectionConfig, fingerprint: string, lastUsedAt: float, tunnel: string|null}>
     */
    private array $open = [];

    /**
     * SSH tunnels of this request, shared by the connections of one profile that go
     * through the same SSH server to the same database server.
     *
     * @var array<string, array{tunnel: SshTunnel, users: int}>
     */
    private array $tunnels = [];

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  string  $fingerprintKey  Secret used to hash settings (APP_KEY).
     * @param  (Closure(): float)|null  $clock  Seconds as float; injectable for tests.
     */
    public function __construct(
        private readonly DatabaseDriverFactory $registry,
        private readonly ExtensionInspector $extensions,
        private readonly ConnectionPolicy $policy,
        private readonly Dispatcher $events,
        private readonly ErrorMessageSanitizer $sanitizer,
        private readonly LoggerInterface $logger,
        private readonly ConnectionLimits $limits,
        #[\SensitiveParameter] private readonly string $fingerprintKey,
        ?Closure $clock = null,
        private readonly ?SshTunnelFactory $tunnelFactory = null,
        private readonly bool $sshEnabled = true,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function limits(): ConnectionLimits
    {
        return $this->limits;
    }

    /**
     * Try the settings on a fresh, throw-away connection. Never throws for connection
     * problems: failures come back as an unsuccessful result with a safe message.
     */
    public function test(ConnectionConfig $config): ConnectionTestResult
    {
        $started = ($this->clock)();
        $driver = null;
        $tunnel = null;

        try {
            $prepared = $this->prepare($config);

            if ($prepared->ssh !== null) {
                // A test gets a tunnel of its own, gone when the test is.
                $tunnel = $this->openTunnel($prepared);
                $prepared = $prepared->withTunnel(new TunnelEndpoint('127.0.0.1', $tunnel->localPort()));
            }

            $driver = $this->registry->make($prepared->type);
            $this->connectDriver($driver, $prepared, $tunnel);
            $result = $driver->testConnection()->withLatency((($this->clock)() - $started) * 1000);
        } catch (Throwable $exception) {
            $safe = $this->toSafeException($exception, $config);
            $result = ConnectionTestResult::failed($safe->getMessage(), $safe->errorCode());
        } finally {
            $driver?->disconnect();
            $tunnel?->stop();
        }

        $this->events->dispatch(new ConnectionTested($config->id, $config->type, $result->success, $result->errorCode));

        return $result;
    }

    /**
     * An open, live driver for the connection (optionally bound to a database).
     * Reuses the connection opened earlier in this request when it is still alive and
     * its settings are unchanged.
     *
     * @throws DatabaseDriverException
     */
    /**
     * Where an engine tool (mysqldump, pg_dump, …) connects for this profile (Phase 9B):
     * the same checks as connection() (driver, policy, resolved address, SSH policy), and
     * a tunnel of its own when the profile uses SSH. Not for file-based engines.
     *
     * @throws DatabaseDriverException
     */
    public function endpoint(ConnectionConfig $config): DatabaseEndpoint
    {
        if ($config->type->isFileBased()) {
            throw new ConnectionFailedException('A file database has no network address.');
        }

        try {
            $prepared = $this->prepare($config);

            if ($prepared->ssh === null) {
                return new DatabaseEndpoint((string) $prepared->connectHost(), (int) $prepared->effectivePort(), $prepared);
            }

            $tunnel = $this->openTunnel($prepared);
        } catch (Throwable $exception) {
            throw $this->toSafeException($exception, $config);
        }

        return new DatabaseEndpoint('127.0.0.1', $tunnel->localPort(), $prepared, static function () use ($tunnel): void {
            $tunnel->stop();
        });
    }

    public function connection(ConnectionConfig $config, ?string $database = null): DatabaseDriverInterface
    {
        if ($database !== null) {
            $config = $config->withDatabase($database);
        }

        $handle = $this->handle($config->id, $config->database);
        $fingerprint = $config->fingerprint($this->fingerprintKey);
        $reconnecting = false;

        if (isset($this->open[$handle])) {
            $entry = $this->open[$handle];

            if ($entry['fingerprint'] === $fingerprint && $this->isAlive($entry['driver'], $entry['lastUsedAt'])) {
                $this->open[$handle]['lastUsedAt'] = ($this->clock)();

                return $entry['driver'];
            }

            $this->close($handle, $entry['fingerprint'] === $fingerprint ? 'stale' : 'settings_changed');
            $reconnecting = true;
        }

        $driver = null;
        $tunnelKey = null;

        try {
            $prepared = $this->prepare($config);

            if ($prepared->ssh !== null) {
                $tunnelKey = $this->acquireTunnel($prepared);
                $prepared = $prepared->withTunnel(new TunnelEndpoint('127.0.0.1', $this->tunnels[$tunnelKey]['tunnel']->localPort()));
            }

            $driver = $this->registry->make($prepared->type);
            $this->connectDriver($driver, $prepared, $tunnelKey === null ? null : $this->tunnels[$tunnelKey]['tunnel']);
        } catch (Throwable $exception) {
            $driver?->disconnect();
            $this->releaseTunnel($tunnelKey);
            $safe = $this->toSafeException($exception, $config);
            $this->events->dispatch(new ConnectionFailed($config->id, $config->type, $config->database, $safe->errorCode()));

            throw $safe;
        }

        $this->open[$handle] = [
            'driver' => $driver,
            'config' => $prepared,
            'fingerprint' => $fingerprint,
            'lastUsedAt' => ($this->clock)(),
            'tunnel' => $tunnelKey,
        ];

        $this->events->dispatch(new ConnectionOpened($config->id, $config->type, $config->database, $config->host, $reconnecting));

        return $driver;
    }

    public function isOpen(string $connectionId, ?string $database = null): bool
    {
        return isset($this->open[$this->handle($connectionId, $database)]);
    }

    /**
     * @return list<array{connectionId: string, database: string|null}>
     */
    public function openConnections(): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['connectionId' => $entry['config']->id, 'database' => $entry['config']->database],
            $this->open,
        ));
    }

    /**
     * Close every open connection (all databases) of a saved connection.
     */
    public function disconnect(string $connectionId): void
    {
        foreach ($this->open as $handle => $entry) {
            if ($entry['config']->id === $connectionId) {
                $this->close($handle, 'requested');
            }
        }
    }

    public function disconnectAll(string $reason = 'requested'): void
    {
        foreach (array_keys($this->open) as $handle) {
            $this->close($handle, $reason);
        }
    }

    /**
     * Query limits for a statement, clamped to the server maximums.
     */
    public function queryOptions(?int $maxRows = null, ?int $timeoutSeconds = null, bool $readOnly = false, ?ConnectionConfig $config = null): QueryOptions
    {
        return new QueryOptions(
            maxRows: $this->clamp($maxRows ?? $this->limits->defaultMaxRows, $this->limits->hardMaxRows),
            timeoutSeconds: $this->clamp($timeoutSeconds ?? $config->queryTimeoutSeconds ?? $this->limits->queryTimeoutDefault, $this->limits->queryTimeoutMax),
            readOnly: $readOnly,
        );
    }

    /**
     * @throws DatabaseDriverException
     */
    private function prepare(ConnectionConfig $config): ConnectionConfig
    {
        if (! $this->registry->has($config->type)) {
            throw DriverNotRegisteredException::for($config->type);
        }

        if (! $this->extensions->isLoaded($config->type->requiredExtension())) {
            throw DriverUnavailableException::missingExtension($config->type);
        }

        $config = $config->withTimeouts(
            $this->clamp($config->connectTimeoutSeconds, $this->limits->connectTimeoutMax),
            $this->clamp($config->queryTimeoutSeconds, $this->limits->queryTimeoutMax),
        );

        if ($config->ssh === null) {
            return $this->policy->authorize($config);
        }

        if (! $this->sshEnabled || $this->tunnelFactory === null || $config->type->isFileBased()) {
            throw new SshTunnelException('ssh_failed', 'SSH tunnels are turned off on this server.');
        }

        [$ssh, $target] = $this->policy->authorizeSsh($config->ssh, $config);

        return $target->withSsh($ssh);
    }

    /**
     * Connect the driver; when it fails behind a tunnel that says why (the database was
     * unreachable from the SSH server, or ssh ended), that is the error reported.
     *
     * @throws Throwable
     */
    private function connectDriver(DatabaseDriverInterface $driver, ConnectionConfig $config, ?SshTunnel $tunnel): void
    {
        try {
            $driver->connect($config);
        } catch (Throwable $exception) {
            $failure = $tunnel?->failure();

            throw $failure ?? $exception;
        }
    }

    private function openTunnel(ConnectionConfig $config): SshTunnel
    {
        if ($this->tunnelFactory === null || $config->ssh === null) {
            throw new SshTunnelException('ssh_failed', 'SSH tunnels are turned off on this server.');
        }

        return $this->tunnelFactory->open($config->ssh, (string) $config->host, (int) $config->effectivePort(), $config->connectTimeoutSeconds);
    }

    /**
     * The key of a running tunnel for this config, opened if needed, with one more user.
     */
    private function acquireTunnel(ConnectionConfig $config): string
    {
        $key = hash_hmac('sha256', (string) json_encode([
            $config->id, $config->ssh?->__debugInfo(), $config->ssh?->password(), $config->ssh?->privateKey(), $config->ssh?->passphrase(),
            $config->host, $config->effectivePort(),
        ]), $this->fingerprintKey);

        if (isset($this->tunnels[$key]) && ! $this->tunnels[$key]['tunnel']->isRunning()) {
            $this->tunnels[$key]['tunnel']->stop();
            unset($this->tunnels[$key]);
        }

        if (! isset($this->tunnels[$key])) {
            $this->tunnels[$key] = ['tunnel' => $this->openTunnel($config), 'users' => 0];
        }

        $this->tunnels[$key]['users']++;

        return $key;
    }

    private function releaseTunnel(?string $key): void
    {
        if ($key === null || ! isset($this->tunnels[$key])) {
            return;
        }

        if (--$this->tunnels[$key]['users'] <= 0) {
            $this->tunnels[$key]['tunnel']->stop();
            unset($this->tunnels[$key]);
        }
    }

    private function isAlive(DatabaseDriverInterface $driver, float $lastUsedAt): bool
    {
        if (! $driver->isConnected()) {
            return false;
        }

        $idle = ($this->clock)() - $lastUsedAt;

        return $idle < $this->limits->pingAfterIdleSeconds || $driver->ping();
    }

    private function close(string $handle, string $reason): void
    {
        $entry = $this->open[$handle] ?? null;

        if ($entry === null) {
            return;
        }

        unset($this->open[$handle]);

        try {
            $entry['driver']->disconnect();
        } catch (Throwable $exception) {
            // disconnect() must not throw; a faulty driver must not break the request.
            $this->logger->warning('Database driver failed to disconnect.', ['driver' => $entry['driver']::class, 'exception' => $exception::class]);
        }

        $this->releaseTunnel($entry['tunnel']);
        $this->events->dispatch(new ConnectionClosed($entry['config']->id, $entry['config']->database, $reason));
    }

    /**
     * Ensure whatever escapes the manager is a DatabaseDriverException with a sanitized
     * message. Unexpected errors are logged (sanitized) and replaced by a generic one.
     */
    private function toSafeException(Throwable $exception, ConnectionConfig $config): DatabaseDriverException
    {
        if (! $exception instanceof DatabaseDriverException) {
            $this->logger->error('Unexpected error while connecting to a database.', [
                'connection' => $config->id,
                'type' => $config->type->value,
                'exception' => $exception::class,
                'message' => $this->sanitizer->sanitize($exception->getMessage(), $config),
            ]);

            return new ConnectionFailedException('An unexpected error occurred while connecting to the database.');
        }

        // Our own wording, naming the SSH host only: nothing from ssh's output.
        if ($exception instanceof SshTunnelException) {
            return $exception;
        }

        $message = $this->sanitizer->sanitize($exception->getMessage(), $config);

        if ($message === $exception->getMessage() || $exception instanceof QueryExecutionException) {
            return $exception;
        }

        $class = $exception::class;

        return new $class($message);
    }

    private function handle(string $connectionId, ?string $database): string
    {
        return $connectionId."\0".($database ?? '');
    }

    private function clamp(int $value, int $max): int
    {
        return max(1, min($value, $max));
    }
}
