<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;

/**
 * Optional driver ability (DriverFeature::ServerMonitoring): what runs on the server.
 *
 * A part the login may not read is null or empty, with a notice; it does not fail the
 * rest. Reads end after READ_TIMEOUT_SECONDS.
 */
interface ServerMonitorInterface
{
    public const READ_TIMEOUT_SECONDS = 10;

    /** Characters of each query that are read. */
    public const QUERY_CHARS = 10_000;

    /**
     * Every session the login may see. Query texts are not masked.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function serverSessions(): SessionList;

    /**
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function serverStatus(): ServerStatus;

    /**
     * Not masked either.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function serverVariables(): VariableList;

    /** Why one query cannot be stopped without ending its session, or null when it can. */
    public function stopQueryUnavailable(): ?string;

    /**
     * Interrupt the query of a session; the session stays open.
     *
     * @return bool False when the session is gone.
     *
     * @throws UnsupportedFeatureException
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function stopQuery(string $sessionId): bool;

    /**
     * End a session. Its open transaction is rolled back.
     *
     * @return bool False when the session is gone.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function killSession(string $sessionId): bool;
}
