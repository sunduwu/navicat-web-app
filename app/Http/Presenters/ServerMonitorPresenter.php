<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\ServerValue;
use App\Data\Database\Monitor\VariableList;

/**
 * JSON shapes of the server monitor. Everything here was masked by ServerMonitorService.
 */
final class ServerMonitorPresenter
{
    /**
     * @param  array{sessions: list<array{session: ServerSession, fingerprint: string, identity: string}>, truncated: bool, notice: string|null, stopUnavailable: string|null}  $list
     * @return array<string, mixed>
     */
    public function processes(array $list, bool $canKill): array
    {
        return [
            'sessions' => array_map(static fn (array $row): array => [
                'id' => $row['session']->id,
                'number' => $row['session']->number,
                'user' => $row['session']->user,
                'host' => $row['session']->host,
                'database' => $row['session']->database,
                'program' => $row['session']->program,
                'state' => $row['session']->state,
                'active' => $row['session']->active,
                'seconds' => $row['session']->seconds,
                'blockedBy' => $row['session']->blockedBy,
                'query' => $row['session']->query,
                'system' => $row['session']->system,
                'own' => $row['session']->own,
                'fingerprint' => $row['fingerprint'],
                'identity' => $row['identity'],
            ], $list['sessions']),
            'truncated' => $list['truncated'],
            'notice' => $list['notice'],
            'stopUnavailable' => $list['stopUnavailable'],
            'canKill' => $canKill,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(ServerStatus $status, int $readAt): array
    {
        return [
            'version' => $status->version,
            'uptimeSeconds' => $status->uptimeSeconds,
            'connections' => $status->connections,
            'maxConnections' => $status->maxConnections,
            'counter' => $status->counter,
            'counterLabel' => $status->counterLabel,
            'values' => $this->values($status->values),
            'notice' => $status->notice,
            'readAt' => $readAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function variables(VariableList $list): array
    {
        return ['variables' => $this->values($list->variables), 'notice' => $list->notice];
    }

    /**
     * @param  list<ServerValue>  $values
     * @return list<array{name: string, value: string|null}>
     */
    private function values(array $values): array
    {
        return array_map(static fn (ServerValue $value): array => ['name' => $value->name, 'value' => $value->value], $values);
    }
}
