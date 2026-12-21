<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Editor\ScriptRequest;
use App\Data\Database\Editor\ScriptRun;
use App\Data\Database\Editor\StatementOutcome;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Enums\DriverFeature;
use App\Enums\Permission;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\ScriptRejectedException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;
use App\Support\Sql\SqlStatement;

/**
 * Runs SQL from the editor (Phase 4).
 *
 * One run = one script, split into statements with the engine's lexical rules and
 * executed in order on ONE connection, so BEGIN … COMMIT inside a script works.
 * Nothing carries over between runs: a transaction still open at the end is rolled back.
 *
 * Safeguards (never based on reading the SQL):
 * - callers authorize the profile ("use") and the sql.execute permission;
 * - users who may neither modify records nor schemas run in the engine's read-only
 *   mode, enforced by the driver (read-only transactions, sessions, PRAGMA query_only);
 * - per-statement timeouts; rows capped per statement and across the run; a limit on
 *   statements and result sets per run;
 * - the database account's own privileges remain the final control.
 */
final class QueryExecutionService
{
    /** Seconds between checks for a cancel request while statements keep finishing. */
    private const CANCEL_POLL_SECONDS = 0.25;

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseMetadataService $metadata,
        private readonly ExplorerCatalog $catalog,
        private readonly ConnectionConfigFactory $configs,
        private readonly QueryRunRegistry $runs,
        private readonly QueryHistoryService $history,
        private readonly EditorLimits $limits,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ScriptRejectedException when nothing could be run as asked
     * @throws DatabaseDriverException when the connection cannot be used at all
     */
    public function run(User $user, ConnectionProfile $profile, ScriptRequest $request): ScriptRun
    {
        $this->metadata->ensureConnected($user, $profile);

        $statements = $this->statements($profile, $request);
        $database = $this->database($user, $profile, $request->database);
        // Read-only unless the user may modify on this connection (a read share never may).
        $readOnly = ! $user->can(Permission::ModifyRecords->value, $profile) && ! $user->can(Permission::ModifySchema->value, $profile);
        $config = $this->configs->fromProfile($profile);
        $driver = $this->connections->connection($config, $profile->type->selectsDatabaseOnConnect() ? $database : null);
        $options = $this->connections->queryOptions($request->maxRows, null, $readOnly, $config);

        if (! $this->runs->start($user->id, $request->runId, $profile->id, $database, $this->sessionId($driver))) {
            throw new ScriptRejectedException('A run with this id is already in progress.', 'run_in_progress');
        }

        try {
            $run = $this->execute($user, $driver, $statements, $request, $options, $database);
        } finally {
            $this->runs->finish($user->id, $request->runId);
        }

        $this->history->record($user, $profile, $request->runsCurrentStatementOnly() ? $statements[0]->sql : $request->sql, $run);
        $this->audit->record('sql.run', $user, [
            'connection_id' => $profile->id,
            'database' => $database,
            'statements' => $run->statementCount,
            'failed' => $run->failedCount(),
            'status' => $run->status(),
            'read_only' => $readOnly,
            'duration_ms' => (int) round($run->totalTimeMs),
        ]);

        return $run;
    }

    /**
     * Ask the server to stop the run's running statement; the run also stops before its
     * next statement.
     *
     * @return bool Whether a running statement was interrupted on the server (false
     *              when the engine cannot cancel statements).
     *
     * @throws ScriptRejectedException when the run is unknown or already finished
     * @throws DatabaseDriverException
     */
    public function cancel(User $user, ConnectionProfile $profile, string $runId): bool
    {
        $run = $this->runs->get($user->id, $runId);

        if ($run === null || $run['profile'] !== $profile->id) {
            throw new ScriptRejectedException('This run has already finished.', 'run_not_found');
        }

        $this->runs->markCancelled($user->id, $runId);
        $this->audit->record('sql.cancel', $user, ['connection_id' => $profile->id]);

        if ($run['session'] === null) {
            return false;
        }

        // A second connection: the first one is busy running the statement.
        $config = $this->configs->fromProfile($profile);
        $driver = $this->connections->connection($config, $profile->type->selectsDatabaseOnConnect() ? $run['database'] : null);

        return $driver->cancelSession($run['session']);
    }

    /**
     * @return non-empty-list<SqlStatement>
     *
     * @throws ScriptRejectedException
     */
    private function statements(ConnectionProfile $profile, ScriptRequest $request): array
    {
        $statements = (new SqlSplitter(SqlDialect::for($profile->type)))->split($request->sql);

        if ($request->runsCurrentStatementOnly()) {
            $current = SqlSplitter::statementAt($statements, (int) $request->cursorLine, (int) $request->cursorColumn);
            $statements = $current === null ? [] : [$current];
        }

        if ($statements === []) {
            throw new ScriptRejectedException('There is no SQL statement to run.', 'empty_script');
        }

        if (count($statements) > $this->limits->maxStatements) {
            throw new ScriptRejectedException(
                sprintf('The script has %d statements; at most %d run at once.', count($statements), $this->limits->maxStatements),
                'too_many_statements',
            );
        }

        return $statements;
    }

    /**
     * The database to run in: the one asked for (it must exist on the server), else the
     * profile's default.
     *
     * @throws ScriptRejectedException
     * @throws DatabaseDriverException
     */
    private function database(User $user, ConnectionProfile $profile, ?string $database): ?string
    {
        if ($database === null) {
            return $profile->database;
        }

        foreach ([false, true] as $refresh) {
            $names = array_column($this->catalog->databases($user, $profile, $refresh), 'name');

            if (in_array($database, $names, true)) {
                return $database;
            }
        }

        throw new ScriptRejectedException(sprintf('Database "%s" does not exist on this server.', $database), 'unknown_database');
    }

    private function sessionId(DatabaseDriverInterface $driver): ?string
    {
        if (! $driver->capabilities()->supports(DriverFeature::QueryCancellation)) {
            return null;
        }

        try {
            return $driver->sessionId();
        } catch (DatabaseDriverException) {
            return null; // the run still works, it just cannot be interrupted mid-statement
        }
    }

    /**
     * @param  non-empty-list<SqlStatement>  $statements
     */
    private function execute(User $user, DatabaseDriverInterface $driver, array $statements, ScriptRequest $request, QueryOptions $options, ?string $database): ScriptRun
    {
        $started = hrtime(true);
        $outcomes = [];
        $cancelled = false;
        $rowBudget = $this->limits->maxTotalRows;
        $resultSets = 0;
        $lastPoll = 0.0;

        foreach ($statements as $index => $statement) {
            $now = hrtime(true) / 1e9;

            if ($index > 0 && $now - $lastPoll >= self::CANCEL_POLL_SECONDS) {
                $lastPoll = $now;

                if ($this->runs->isCancelled($user->id, $request->runId)) {
                    $cancelled = true;

                    break;
                }
            }

            $omitRows = $rowBudget <= 0 || $resultSets >= $this->limits->maxResultSets;
            $statementOptions = new QueryOptions(
                maxRows: $omitRows ? 1 : min($options->maxRows, $rowBudget),
                timeoutSeconds: $options->timeoutSeconds,
                readOnly: $options->readOnly,
            );
            $statementStarted = hrtime(true);

            try {
                $result = $driver->executeQuery($statement->sql, [], $statementOptions);
                $rowsOmitted = $omitRows && $result->hasResultSet();

                if ($result->hasResultSet() && ! $omitRows) {
                    $resultSets++;
                    $rowBudget -= $result->rowCount();
                }

                // Further result sets of a batch (SQL Server) share the run's budget.
                $more = [];
                $omittedParts = [];

                foreach ($result->moreResults as $position => $part) {
                    if (! $part->hasResultSet()) {
                        $more[] = $part;

                        continue;
                    }

                    if ($rowBudget <= 0 || $resultSets >= $this->limits->maxResultSets) {
                        $more[] = $this->withoutRows($part, true);
                        $omittedParts[] = $position;

                        continue;
                    }

                    $resultSets++;

                    if ($part->rowCount() > $rowBudget) {
                        $part = new QueryResult($part->columns, array_slice($part->rows, 0, $rowBudget), $part->executionTimeMs, $part->affectedRows, true, null, $part->messages);
                    }

                    $rowBudget -= $part->rowCount();
                    $more[] = $part;
                }

                $kept = $rowsOmitted ? $this->withoutRows($result, true) : $result;

                $outcomes[] = new StatementOutcome(
                    $index,
                    $statement,
                    StatementOutcome::SUCCEEDED,
                    new QueryResult($kept->columns, $kept->rows, $kept->executionTimeMs, $kept->affectedRows, $kept->truncated, $kept->totalRows, $kept->messages, $more),
                    executionTimeMs: $result->executionTimeMs,
                    rowsOmitted: $rowsOmitted,
                    omittedParts: $omittedParts,
                );
            } catch (DatabaseDriverException $exception) {
                $wasCancelled = $this->runs->isCancelled($user->id, $request->runId);
                $outcomes[] = new StatementOutcome(
                    $index,
                    $statement,
                    $wasCancelled ? StatementOutcome::CANCELLED : StatementOutcome::FAILED,
                    errorCode: $wasCancelled ? 'cancelled' : $exception->errorCode(),
                    errorMessage: $wasCancelled ? 'The statement was cancelled.' : $exception->getMessage(),
                    sqlState: $exception instanceof QueryExecutionException ? $exception->sqlState : null,
                    engineCode: $exception instanceof QueryExecutionException ? $exception->engineCode : null,
                    executionTimeMs: (hrtime(true) - $statementStarted) / 1e6,
                );

                if ($wasCancelled) {
                    $cancelled = true;

                    break;
                }

                // A lost connection ends the run whatever stopOnError says.
                if ($request->stopOnError || $exception instanceof DatabaseConnectionException) {
                    break;
                }
            }
        }

        return new ScriptRun(
            runId: $request->runId,
            database: $database,
            outcomes: $outcomes,
            statementCount: count($statements),
            totalTimeMs: (hrtime(true) - $started) / 1e6,
            cancelled: $cancelled,
            transactionRolledBack: $this->rollBackOpenTransaction($driver),
            readOnly: $options->readOnly,
        );
    }

    private function withoutRows(QueryResult $result, bool $truncated): QueryResult
    {
        return new QueryResult($result->columns, [], $result->executionTimeMs, $result->affectedRows, $truncated, null, $result->messages);
    }

    /**
     * Nothing carries over between runs: roll back what the script left open now,
     * rather than leaving it to the connection closing at the end of the request.
     */
    private function rollBackOpenTransaction(DatabaseDriverInterface $driver): bool
    {
        try {
            if (! $driver->isConnected() || ! $driver->inTransaction()) {
                return false;
            }
        } catch (DatabaseDriverException) {
            return false;
        }

        $driver->rollBackTransaction();

        return true;
    }
}
