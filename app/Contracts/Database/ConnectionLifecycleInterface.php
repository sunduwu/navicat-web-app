<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\UnsupportedFeatureException;

/**
 * Opening, checking and closing ONE physical connection.
 *
 * Callers never call these directly: DatabaseConnectionManager owns the lifecycle
 * (policy checks, reuse, reconnects, events). The native handle (PDO, sqlsrv resource,
 * OCI connection) stays private to the driver and is never returned.
 */
interface ConnectionLifecycleInterface
{
    /**
     * Open the connection. Must honour $config->connectTimeoutSeconds, connect to
     * $config->connectHost() (the policy-validated address) and apply SSL settings or throw
     * UnsupportedFeatureException if the requested SSL mode cannot be honoured.
     * Calling connect() on a connected driver first closes the existing connection.
     *
     * @throws AuthenticationFailedException
     * @throws ConnectionTimeoutException
     * @throws ConnectionFailedException
     * @throws UnsupportedFeatureException
     */
    public function connect(ConnectionConfig $config): void;

    /**
     * Close the connection. Idempotent and never throws.
     */
    public function disconnect(): void;

    public function isConnected(): bool;

    /**
     * Cheap liveness probe (e.g. "SELECT 1"). Returns false instead of throwing.
     */
    public function ping(): bool;

    /**
     * Verify the open connection and gather details for the "Test connection" dialog.
     * Latency is measured by the manager.
     *
     * @throws NotConnectedException
     */
    public function testConnection(): ConnectionTestResult;

    /**
     * @throws NotConnectedException
     */
    public function serverVersion(): ?string;
}
