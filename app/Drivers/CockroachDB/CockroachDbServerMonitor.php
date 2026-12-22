<?php

declare(strict_types=1);

namespace App\Drivers\CockroachDB;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Exceptions\Database\QueryExecutionException;
use PDO;
use PDOException;

/**
 * The server monitor on CockroachDB, in place of PostgreSQL's: pg_stat_activity is empty
 * there. Session ids are those of sessionId(). SHOW CLUSTER SESSIONS names neither the
 * database of a session nor what it waits for.
 */
trait CockroachDbServerMonitor
{
    public function serverSessions(): SessionList
    {
        $own = $this->crdbSessionId;
        $rows = $this->monitorRows(sprintf(<<<'SQL'
            SELECT session_id, user_name, client_address, application_name, left(active_queries, %1$d) AS active_queries,
                left(last_active_query, %1$d) AS last_active_query,
                floor(extract(epoch FROM (now() - active_query_start::TIMESTAMPTZ)))::INT8 AS seconds
            FROM [SHOW CLUSTER SESSIONS] WHERE status <> 'CLOSED'
            SQL, ServerMonitorInterface::QUERY_CHARS));

        $sessions = [];
        foreach ($rows as $row) {
            $active = $this->monitorQuery($row['active_queries']);
            $id = (string) $row['session_id'];

            $sessions[] = new ServerSession(
                id: 'crdb:'.$id,
                number: $id,
                user: $this->monitorName($row['user_name']),
                host: $this->monitorName($row['client_address']),
                database: null,
                program: $this->monitorName($row['application_name']),
                state: $active === null ? 'idle' : 'executing',
                active: $active !== null,
                seconds: $active === null ? null : $this->monitorSeconds($row['seconds']),
                query: $active ?? $this->monitorQuery($row['last_active_query']),
                own: $id === $own,
            );
        }

        $admin = $this->optionalMonitorRows('SELECT crdb_internal.is_admin() AS held');

        return new SessionList($sessions, in_array($admin[0]['held'] ?? null, [true, 't', 1], true)
            ? null
            : 'This login may see only its own sessions. It needs the VIEWACTIVITY privilege to see all of them.');
    }

    public function serverStatus(): ServerStatus
    {
        $rows = $this->optionalMonitorRows('SELECT name, sum(value) AS value FROM crdb_internal.node_metrics GROUP BY name ORDER BY name');
        $values = $this->monitorValues($rows);

        return new ServerStatus(
            version: $this->serverVersion(),
            uptimeSeconds: $this->monitorInt($values['sys.uptime'] ?? null),
            connections: $this->monitorInt($values['sql.conns'] ?? null),
            maxConnections: null,
            counter: $this->monitorFloat($values['sql.query.count'] ?? null),
            counterLabel: 'queries/s',
            values: $this->serverValues($values),
            notice: $rows === null
                ? 'This login may not read the server\'s status. It needs the VIEWCLUSTERMETADATA privilege.'
                : 'These are the figures of the node this connection uses, not of the whole cluster.',
        );
    }

    public function serverVariables(): VariableList
    {
        $rows = $this->optionalMonitorRows('SELECT variable AS name, value FROM [SHOW CLUSTER SETTINGS] ORDER BY variable');

        return new VariableList($this->serverValues($this->monitorValues($rows)), $rows === null
            ? 'This login may not read the cluster settings. It needs the VIEWCLUSTERSETTING privilege.'
            : null);
    }

    public function stopQuery(string $sessionId): bool
    {
        if ($this->cancelSession($sessionId)) {
            return true;
        }

        // Nothing was interrupted, yet the session may still be there.
        return $this->hasSession(substr($sessionId, 5))
            ? throw new QueryExecutionException('CockroachDB did not stop this query. It has ended, or it cannot be stopped while it opens a cursor.')
            : false;
    }

    public function killSession(string $sessionId): bool
    {
        if (preg_match('/^crdb:([0-9a-f]{32})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            if (! $this->hasSession($parts[1])) {
                return false;
            }

            $cancel = $this->pdo()->prepare('CANCEL SESSION IF EXISTS ?');
            $cancel->bindValue(1, $parts[1], PDO::PARAM_STR);
            $cancel->execute();

            return true;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    private function hasSession(string $id): bool
    {
        try {
            $find = $this->pdo()->prepare("SELECT count(*) FROM [SHOW CLUSTER SESSIONS] WHERE session_id = ? AND status <> 'CLOSED'");
            $find->bindValue(1, $id, PDO::PARAM_STR);
            $find->execute();

            return (int) $find->fetchColumn() > 0;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }
}
