<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\TableDataRequest;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use App\Exceptions\Database\UnsupportedFeatureException;

/**
 * Statement execution and table data paging.
 */
interface QueryExecutorInterface
{
    /**
     * Execute ONE statement. Splitting scripts into statements is engine-specific and
     * done by the caller with the engine's splitter (Phase 4).
     *
     * The driver must:
     * - bind $bindings as parameters, never interpolate them;
     * - enforce $options->timeoutSeconds with the engine's timeout mechanism;
     * - stream rows and stop after $options->maxRows (+1 to set QueryResult::$truncated);
     * - enforce $options->readOnly at engine level or throw UnsupportedFeatureException;
     * - convert every cell to a JSON-safe value (see QueryResult).
     *
     * @param  array<int|string, scalar|null>  $bindings
     *
     * @throws QueryExecutionException
     * @throws QueryTimeoutException when the statement exceeded $options->timeoutSeconds
     * @throws UnsupportedFeatureException
     * @throws NotConnectedException
     */
    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult;

    /**
     * One page of table rows using the engine's own pagination syntax (LIMIT/OFFSET,
     * OFFSET…FETCH, ROWNUM…). Sort columns are validated against the table's columns.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function getTableData(TableReference $table, TableDataRequest $request, ?QueryOptions $options = null): QueryResult;

    /**
     * Whether a transaction opened by the user's own statements (BEGIN, START
     * TRANSACTION…) is still open on this connection.
     *
     * @throws NotConnectedException
     */
    public function inTransaction(): bool;

    /**
     * Roll back a transaction the user's statements left open. Does nothing when none
     * is open; drops the connection if the rollback itself fails.
     */
    public function rollBackTransaction(): void;

    /**
     * The server's id for this connection's session, used to cancel its running
     * statement from another connection. Null when the engine cannot cancel statements.
     *
     * @throws NotConnectedException
     * @throws QueryExecutionException
     */
    public function sessionId(): ?string;

    /**
     * Cancel the statement running in another session of the same server (the session
     * stays open). $sessionId comes from sessionId(), never from user input.
     *
     * @return bool Whether the server accepted the request.
     *
     * @throws UnsupportedFeatureException when the engine cannot cancel statements
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function cancelSession(string $sessionId): bool;

    /**
     * Quote a single identifier part (table, column, schema) in the engine's syntax,
     * escaping embedded quote characters: `a``b` (MySQL), "a""b" (PostgreSQL/Oracle/SQLite), [a]]b] (SQL Server).
     */
    public function quoteIdentifier(string $identifier): string;
}
