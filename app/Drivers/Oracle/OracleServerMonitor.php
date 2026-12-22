<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Drivers\Pdo\ReadsServerMonitor;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;
use PDOException;

/**
 * The server monitor on Oracle, of the instance this connection uses. Session ids are
 * "sid,serial#", as ALTER SYSTEM takes them.
 */
trait OracleServerMonitor
{
    use ReadsServerMonitor;

    public function serverSessions(): SessionList
    {
        try {
            // V$SQL.SQL_TEXT holds the first 1,000 characters of a statement.
            $rows = $this->monitorRows(<<<'SQL'
                SELECT s.sid, s.serial# AS serial, s.username, s.machine, s.schemaname, s.program, s.status, s.type, s.event,
                    s.last_call_et AS seconds, CASE WHEN s.blocking_session_status = 'VALID' THEN s.blocking_session END AS blocked_by,
                    q.sql_text AS query, CASE WHEN s.sid = SYS_CONTEXT('USERENV', 'SID') THEN 1 ELSE 0 END AS own
                FROM v$session s
                LEFT JOIN v$sql q ON q.sql_id = COALESCE(s.sql_id, s.prev_sql_id)
                    AND q.child_number = CASE WHEN s.sql_id IS NULL THEN s.prev_child_number ELSE s.sql_child_number END
                SQL);
        } catch (QueryExecutionException $exception) {
            if (in_array(OracleErrorClassifier::oraCode($exception->getMessage()), [942, 1031], true)) {
                return new SessionList([], 'This login may not read V$SESSION. It needs the SELECT_CATALOG_ROLE role.');
            }

            throw $exception;
        }

        $sessions = [];
        foreach ($rows as $row) {
            $active = $row['status'] === 'ACTIVE';

            $sessions[] = new ServerSession(
                id: $row['sid'].','.$row['serial'],
                number: (string) $row['sid'],
                user: $this->monitorName($row['username']),
                host: $this->monitorName($row['machine']),
                database: $this->monitorName($row['schemaname']),
                program: $this->monitorName($row['program']),
                state: $active ? ($row['blocked_by'] === null ? 'executing' : strtolower((string) $row['event'])) : ($row['status'] === 'INACTIVE' ? 'idle' : strtolower((string) $row['status'])),
                active: $active,
                seconds: $this->monitorSeconds($row['seconds']),
                blockedBy: $row['blocked_by'] === null ? [] : [(string) $row['blocked_by']],
                query: $this->monitorQuery($row['query']),
                system: $row['type'] === 'BACKGROUND',
                own: (int) $row['own'] === 1,
            );
        }

        return new SessionList($sessions);
    }

    public function serverStatus(): ServerStatus
    {
        $instance = $this->optionalMonitorRows('SELECT ROUND((SYSDATE - startup_time) * 86400) AS uptime FROM v$instance');
        $connections = $this->optionalMonitorRows("SELECT COUNT(*) AS value FROM v\$session WHERE type = 'USER'");
        $limit = $this->optionalMonitorRows("SELECT value FROM v\$parameter WHERE name = 'sessions'");
        $rows = $this->optionalMonitorRows('SELECT name, value FROM v$sysstat ORDER BY name');
        $values = $this->monitorValues($rows);

        return new ServerStatus(
            version: $this->serverVersion(),
            uptimeSeconds: $this->monitorInt($instance[0]['uptime'] ?? null),
            connections: $this->monitorInt($connections[0]['value'] ?? null),
            maxConnections: $this->monitorInt($limit[0]['value'] ?? null),
            counter: $this->monitorFloat($values['execute count'] ?? null),
            counterLabel: 'executions/s',
            values: $this->serverValues($values),
            notice: $rows === null ? 'This login may not read V$SYSSTAT. It needs the SELECT_CATALOG_ROLE role.' : null,
        );
    }

    public function serverVariables(): VariableList
    {
        $rows = $this->optionalMonitorRows('SELECT name, value FROM v$parameter ORDER BY name');

        return new VariableList($this->serverValues($this->monitorValues($rows)), $rows === null
            ? 'This login may not read V$PARAMETER. It needs the SELECT_CATALOG_ROLE role.'
            : null);
    }

    public function stopQueryUnavailable(): ?string
    {
        return $this->canCancel ? null : 'Stop Query needs Oracle 18c or later and the ALTER SYSTEM privilege.';
    }

    public function stopQuery(string $sessionId): bool
    {
        if (($reason = $this->stopQueryUnavailable()) !== null) {
            throw new UnsupportedFeatureException($reason);
        }

        return $this->cancelSession($sessionId);
    }

    public function killSession(string $sessionId): bool
    {
        if (preg_match('/^(\d{1,10}),(\d{1,10})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            // ALTER SYSTEM takes no bound parameter; both parts are digits only.
            $this->pdo()->exec(sprintf("ALTER SYSTEM KILL SESSION '%d,%d' IMMEDIATE", (int) $parts[1], (int) $parts[2]));

            return true;
        } catch (PDOException $exception) {
            return match (OracleErrorClassifier::oraCode($exception->getMessage())) {
                // The session no longer exists.
                30 => false,
                // Marked for kill: it ends as soon as its work is rolled back.
                31 => true,
                default => throw $this->classifyStatementError($exception, null),
            };
        }
    }
}
