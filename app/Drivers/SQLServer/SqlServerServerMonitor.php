<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Drivers\Pdo\ReadsServerMonitor;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;
use PDO;
use PDOException;

/**
 * The server monitor on SQL Server. Session ids are those of sessionId(): the session
 * number and its login time, because the numbers are used again.
 */
trait SqlServerServerMonitor
{
    use ReadsServerMonitor;

    public function serverSessions(): SessionList
    {
        $all = $this->viewsServerState();
        // The connection list and the query texts need VIEW SERVER STATE.
        $query = $all ? sprintf('LEFT(t.text, %d)', ServerMonitorInterface::QUERY_CHARS) : 'CAST(NULL AS nvarchar(1))';
        $host = $all ? 'COALESCE(s.host_name, c.client_net_address)' : 's.host_name';
        $texts = $all
            ? 'LEFT JOIN sys.dm_exec_connections c ON c.session_id = s.session_id AND c.net_transport <> \'Session\' '
                .'OUTER APPLY sys.dm_exec_sql_text(COALESCE(r.sql_handle, c.most_recent_sql_handle)) t'
            : '';
        $rows = $this->monitorRows(<<<SQL
            SELECT s.session_id AS number, DATEDIFF_BIG(MILLISECOND, '19700101', s.login_time) AS started, s.login_name,
                {$host} AS host, DB_NAME(COALESCE(r.database_id, s.database_id)) AS db, s.program_name,
                COALESCE(r.status, s.status) AS status, CASE WHEN r.session_id IS NULL THEN 0 ELSE 1 END AS running,
                CASE WHEN r.session_id IS NULL THEN DATEDIFF_BIG(SECOND, COALESCE(s.last_request_end_time, s.login_time), GETDATE())
                    ELSE DATEDIFF_BIG(SECOND, r.start_time, GETDATE()) END AS seconds,
                NULLIF(r.blocking_session_id, 0) AS blocked_by, {$query} AS query,
                CAST(s.is_user_process AS int) AS is_user_process, CASE WHEN s.session_id = @@SPID THEN 1 ELSE 0 END AS own
            FROM sys.dm_exec_sessions s
            LEFT JOIN sys.dm_exec_requests r ON r.session_id = s.session_id
            {$texts}
            SQL);

        $sessions = [];
        foreach ($rows as $row) {
            $id = $row['number'].':'.$row['started'];
            $running = (int) $row['running'] === 1;
            $blocker = $this->monitorInt($row['blocked_by']);

            // A session with several open result sets (MARS) has several requests: one row.
            $sessions[$id] ??= new ServerSession(
                id: $id,
                number: (string) $row['number'],
                user: $this->monitorName($row['login_name']),
                host: $this->monitorName($row['host']),
                database: $this->monitorName($row['db']),
                program: $this->monitorName($row['program_name']),
                state: $running ? ($row['status'] === 'running' ? 'executing' : (string) $row['status']) : ($row['status'] === 'sleeping' ? 'idle' : (string) $row['status']),
                active: $running,
                seconds: $this->monitorSeconds($row['seconds']),
                // Negative: not a session but an orphaned transaction or a latch.
                blockedBy: $blocker !== null && $blocker > 0 ? [(string) $blocker] : [],
                query: $this->monitorQuery($row['query']),
                system: (int) $row['is_user_process'] !== 1,
                own: (int) $row['own'] === 1,
            );
        }

        return new SessionList(array_values($sessions), $all
            ? null
            : 'This login sees only its own session. It needs the VIEW SERVER STATE permission to see all of them.');
    }

    public function serverStatus(): ServerStatus
    {
        $limit = $this->optionalMonitorRows('SELECT @@MAX_CONNECTIONS AS value');

        if (! $this->viewsServerState()) {
            return new ServerStatus($this->serverVersion(), null, null, $this->monitorInt($limit[0]['value'] ?? null), null, 'batches/s', [],
                'This login may not read the server\'s status. It needs the VIEW SERVER STATE permission.');
        }

        $uptime = $this->optionalMonitorRows('SELECT DATEDIFF_BIG(SECOND, sqlserver_start_time, GETDATE()) AS value FROM sys.dm_os_sys_info');
        $connections = $this->optionalMonitorRows('SELECT COUNT(*) AS value FROM sys.dm_exec_sessions WHERE is_user_process = 1');
        // Counters named "…/sec" count up since the server started.
        $values = $this->monitorValues($this->optionalMonitorRows(<<<'SQL'
            SELECT RTRIM(SUBSTRING(object_name, CHARINDEX(':', object_name) + 1, 128)) + ': ' + RTRIM(counter_name) AS name, cntr_value AS value
            FROM sys.dm_os_performance_counters
            WHERE instance_name = '' AND (object_name LIKE '%:General Statistics%' OR object_name LIKE '%:SQL Statistics%'
                OR object_name LIKE '%:Buffer Manager%' OR object_name LIKE '%:Memory Manager%' OR object_name LIKE '%:Access Methods%')
            ORDER BY object_name, counter_name
            SQL));

        return new ServerStatus(
            version: $this->serverVersion(),
            uptimeSeconds: $this->monitorInt($uptime[0]['value'] ?? null),
            connections: $this->monitorInt($connections[0]['value'] ?? null),
            maxConnections: $this->monitorInt($limit[0]['value'] ?? null),
            counter: $this->monitorFloat($values['SQL Statistics: Batch Requests/sec'] ?? null),
            counterLabel: 'batches/s',
            values: $this->serverValues($values),
        );
    }

    public function serverVariables(): VariableList
    {
        return new VariableList($this->serverValues($this->monitorValues($this->monitorRows(
            'SELECT name, CAST(value_in_use AS nvarchar(200)) AS value FROM sys.configurations ORDER BY name',
        ))));
    }

    public function stopQueryUnavailable(): ?string
    {
        return 'SQL Server cannot stop one query. Kill the session instead.';
    }

    /** Never cancelSession(): on SQL Server it ends the session. */
    public function stopQuery(string $sessionId): bool
    {
        throw new UnsupportedFeatureException((string) $this->stopQueryUnavailable());
    }

    public function killSession(string $sessionId): bool
    {
        if (preg_match('/^(\d{1,5}):(\d{1,20})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            $statement = $this->pdo()->prepare("SELECT COUNT(*) FROM sys.dm_exec_sessions WHERE session_id = ? AND DATEDIFF_BIG(MILLISECOND, '19700101', login_time) = ?");
            $statement->bindValue(1, (int) $parts[1], PDO::PARAM_INT);
            $statement->bindValue(2, $parts[2], PDO::PARAM_STR);
            $statement->execute();
            $found = (int) $statement->fetchColumn() === 1;
            $statement->closeCursor();

            if (! $found) {
                return false;
            }

            // KILL takes no bound parameter; the number is digits only.
            $this->pdo()->exec('KILL '.(int) $parts[1]);

            return true;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    private function viewsServerState(): bool
    {
        $rows = $this->optionalMonitorRows("SELECT HAS_PERMS_BY_NAME(NULL, NULL, 'VIEW SERVER STATE') AS held");

        return (int) ($rows[0]['held'] ?? 0) === 1;
    }
}
