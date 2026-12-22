<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Drivers\Pdo\ReadsServerMonitor;
use App\Exceptions\Database\QueryExecutionException;
use PDOException;

/**
 * The server monitor on MySQL and MariaDB. Connection ids are not used again while the
 * server runs, so an id alone names a session.
 */
trait MySqlServerMonitor
{
    use ReadsServerMonitor;

    public function serverSessions(): SessionList
    {
        $own = $this->pdo === null ? null : $this->sessionId();
        $blockers = $this->blockingSessions();
        $sessions = [];

        foreach ($this->monitorRows('SHOW FULL PROCESSLIST') as $row) {
            $id = (string) $row['id'];
            $command = (string) ($row['command'] ?? '');
            $system = in_array($row['user'], ['system user', 'event_scheduler'], true) || $command === 'Daemon' || str_starts_with($command, 'Binlog Dump');
            $active = ! in_array($command, ['Sleep', 'Daemon'], true);

            $sessions[] = new ServerSession(
                id: $id,
                number: $id,
                user: $this->monitorName($row['user']),
                host: $this->monitorName($row['host']),
                database: $this->monitorName($row['db'] ?? null),
                program: null,
                state: $active
                    ? ($this->monitorName($row['state'] ?? null) ?? ($command === 'Query' ? 'executing' : strtolower($command)))
                    : ($command === 'Sleep' ? 'idle' : strtolower($command)),
                active: $active,
                seconds: $this->monitorSeconds($row['time'] ?? null),
                blockedBy: $blockers[$id] ?? [],
                query: $this->monitorQuery($row['info'] ?? null),
                system: $system,
                own: $id === $own,
            );
        }

        return new SessionList($sessions, $this->seesEverySession()
            ? null
            : 'This login may see only its own sessions. It needs the PROCESS privilege to see all of them.');
    }

    public function serverStatus(): ServerStatus
    {
        $values = $this->monitorValues($this->monitorRows('SHOW GLOBAL STATUS'));
        $limit = $this->optionalMonitorRows('SELECT @@GLOBAL.max_connections AS value');

        return new ServerStatus(
            version: $this->serverVersion(),
            uptimeSeconds: $this->monitorInt($values['Uptime'] ?? null),
            connections: $this->monitorInt($values['Threads_connected'] ?? null),
            maxConnections: $this->monitorInt($limit[0]['value'] ?? null),
            counter: $this->monitorFloat($values['Questions'] ?? null),
            counterLabel: 'queries/s',
            values: $this->serverValues($values),
        );
    }

    public function serverVariables(): VariableList
    {
        return new VariableList($this->serverValues($this->monitorValues($this->monitorRows('SHOW GLOBAL VARIABLES'))));
    }

    public function stopQueryUnavailable(): ?string
    {
        return null;
    }

    public function stopQuery(string $sessionId): bool
    {
        return $this->cancelSession($sessionId);
    }

    public function killSession(string $sessionId): bool
    {
        if (preg_match('/^\d{1,20}$/', $sessionId) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            // KILL takes no bound parameter; the id is digits only.
            $this->pdo()->exec('KILL CONNECTION '.$sessionId);

            return true;
        } catch (PDOException $exception) {
            // 1094: unknown thread id.
            if ($this->mysqlErrorNumber($exception) === 1094) {
                return false;
            }

            throw $this->classifyStatementError($exception, null);
        }
    }

    /**
     * Sessions that wait for an InnoDB lock, with those that hold it. Needs PROCESS (and
     * on MySQL 8 SELECT on performance_schema): empty without.
     *
     * @return array<string, list<string>>
     */
    private function blockingSessions(): array
    {
        [$table, $waiting, $blocking] = ! $this->isMariaDb && $this->serverVersionAtLeast('8.0.1')
            ? ['performance_schema.data_lock_waits', 'REQUESTING_ENGINE_TRANSACTION_ID', 'BLOCKING_ENGINE_TRANSACTION_ID']
            : ['information_schema.INNODB_LOCK_WAITS', 'requesting_trx_id', 'blocking_trx_id'];

        $rows = $this->optionalMonitorRows(
            'SELECT DISTINCT r.trx_mysql_thread_id AS waiting, b.trx_mysql_thread_id AS blocking '
            ."FROM {$table} w "
            ."JOIN information_schema.INNODB_TRX r ON r.trx_id = w.{$waiting} "
            ."JOIN information_schema.INNODB_TRX b ON b.trx_id = w.{$blocking}",
        );

        $blockers = [];
        foreach ($rows ?? [] as $row) {
            $blockers[(string) $row['waiting']][] = (string) $row['blocking'];
        }

        return $blockers;
    }

    /** Whether this account holds PROCESS. A privilege that comes from a role is not seen here. */
    private function seesEverySession(): bool
    {
        $rows = $this->optionalMonitorRows(
            "SELECT COUNT(*) AS held FROM information_schema.USER_PRIVILEGES WHERE PRIVILEGE_TYPE = 'PROCESS' "
            ."AND GRANTEE = CONCAT('''', SUBSTRING_INDEX(CURRENT_USER(), '@', 1), '''@''', SUBSTRING_INDEX(CURRENT_USER(), '@', -1), '''')",
        );

        return $rows === null || $rows === [] || (int) $rows[0]['held'] > 0;
    }
}
