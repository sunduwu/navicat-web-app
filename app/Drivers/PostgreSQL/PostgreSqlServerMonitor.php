<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Drivers\Pdo\ReadsServerMonitor;
use App\Exceptions\Database\QueryExecutionException;
use PDO;
use PDOException;

/**
 * The server monitor on PostgreSQL. Session ids are those of sessionId(): the pid and
 * the backend's start, because pids are used again.
 */
trait PostgreSqlServerMonitor
{
    use ReadsServerMonitor;

    public function serverSessions(): SessionList
    {
        $chars = ServerMonitorInterface::QUERY_CHARS;
        // to_jsonb(a): backend_type exists since PostgreSQL 10 only. pg_blocking_pids()
        // holds up the lock manager, so only sessions that wait for a lock are asked.
        $rows = $this->monitorRows(<<<SQL
            SELECT pid, (EXTRACT(EPOCH FROM backend_start) * 1000000)::bigint::text AS started, usename::text AS usename,
                COALESCE(host(client_addr), client_hostname, CASE WHEN client_port = -1 THEN 'local' END) AS client,
                datname::text AS datname, application_name, state,
                FLOOR(EXTRACT(EPOCH FROM clock_timestamp() - CASE WHEN state = 'active' THEN query_start ELSE state_change END))::bigint AS seconds,
                left(query, {$chars}) AS query,
                CASE WHEN wait_event_type = 'Lock' THEN array_to_string(pg_blocking_pids(pid), ',') END AS blocked_by,
                to_jsonb(a) ->> 'backend_type' AS backend_type, pid = pg_backend_pid() AS own
            FROM pg_stat_activity a
            SQL);

        $hidden = false;
        $sessions = [];
        foreach ($rows as $row) {
            // Without a type the server is older than 10 (client sessions only) or hides it;
            // the server's own processes then have neither user nor database.
            $system = $row['backend_type'] === null
                ? $row['usename'] === null && $row['datname'] === null
                : $row['backend_type'] !== 'client backend';
            $secret = $row['query'] === '<insufficient privilege>';
            $hidden = $hidden || $secret;
            $state = $this->monitorName($row['state']);
            $blockers = (string) ($row['blocked_by'] ?? '');

            $sessions[] = new ServerSession(
                id: $row['pid'].':'.$row['started'],
                number: (string) $row['pid'],
                user: $this->monitorName($row['usename']),
                host: $this->monitorName($row['client']),
                database: $this->monitorName($row['datname']),
                program: $this->monitorName($row['application_name']),
                state: $state === 'active' ? 'executing' : ($state ?? ($system ? $this->monitorName($row['backend_type']) : null) ?? 'hidden'),
                active: $state === 'active',
                seconds: $this->monitorSeconds($row['seconds']),
                blockedBy: $blockers === '' ? [] : array_values(array_unique(explode(',', $blockers))),
                query: $secret ? null : $this->monitorQuery($row['query']),
                system: $system,
                own: in_array($row['own'], [true, 't', 1], true),
            );
        }

        return new SessionList($sessions, $hidden
            ? 'This login may not see what other users run. It needs the pg_read_all_stats role to see all of it.'
            : null);
    }

    public function serverStatus(): ServerStatus
    {
        $head = $this->monitorRows(<<<'SQL'
            SELECT FLOOR(EXTRACT(EPOCH FROM clock_timestamp() - pg_postmaster_start_time()))::bigint AS uptime,
                (SELECT count(*) FROM pg_stat_activity WHERE datname IS NOT NULL) AS connections,
                current_setting('max_connections')::int AS max_connections
            SQL)[0] ?? [];
        $totals = $this->monitorRows(<<<'SQL'
            SELECT sum(xact_commit)::bigint AS xact_commit, sum(xact_rollback)::bigint AS xact_rollback,
                sum(blks_read)::bigint AS blks_read, sum(blks_hit)::bigint AS blks_hit,
                sum(tup_returned)::bigint AS tup_returned, sum(tup_fetched)::bigint AS tup_fetched,
                sum(tup_inserted)::bigint AS tup_inserted, sum(tup_updated)::bigint AS tup_updated, sum(tup_deleted)::bigint AS tup_deleted,
                sum(conflicts)::bigint AS conflicts, sum(deadlocks)::bigint AS deadlocks,
                sum(temp_files)::bigint AS temp_files, sum(temp_bytes)::bigint AS temp_bytes
            FROM pg_stat_database
            SQL)[0] ?? [];
        $commits = $this->monitorFloat($totals['xact_commit'] ?? null);

        return new ServerStatus(
            version: $this->serverVersion(),
            uptimeSeconds: $this->monitorInt($head['uptime'] ?? null),
            connections: $this->monitorInt($head['connections'] ?? null),
            maxConnections: $this->monitorInt($head['max_connections'] ?? null),
            counter: $commits === null ? null : $commits + (float) $this->monitorFloat($totals['xact_rollback'] ?? null),
            counterLabel: 'transactions/s',
            values: $this->serverValues(array_map($this->monitorText(...), $totals)),
        );
    }

    public function serverVariables(): VariableList
    {
        return new VariableList($this->serverValues($this->monitorValues($this->monitorRows(
            "SELECT name, setting || COALESCE(' ' || unit, '') AS value FROM pg_settings ORDER BY name",
        ))));
    }

    public function stopQueryUnavailable(): ?string
    {
        return null;
    }

    public function stopQuery(string $sessionId): bool
    {
        $this->requireKnownStart($sessionId);

        return $this->cancelSession($sessionId);
    }

    /** Without the start a pid could by now belong to another session. */
    private function requireKnownStart(string $sessionId): void
    {
        if (str_ends_with($sessionId, ':')) {
            throw new QueryExecutionException('This login may not see when this session started, so it cannot be stopped safely. It needs the pg_read_all_stats role.');
        }
    }

    public function killSession(string $sessionId): bool
    {
        $this->requireKnownStart($sessionId);

        if (preg_match('/^(\d{1,10}):(\d{1,20})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            $statement = $this->pdo()->prepare(
                'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE pid = ? AND (EXTRACT(EPOCH FROM backend_start) * 1000000)::bigint = ?',
            );
            $statement->bindValue(1, (int) $parts[1], PDO::PARAM_INT);
            $statement->bindValue(2, $parts[2], PDO::PARAM_STR);
            $statement->execute();

            return in_array($statement->fetchColumn(), [true, 't', 1], true);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }
}
