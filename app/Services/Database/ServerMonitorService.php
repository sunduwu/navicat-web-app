<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\ServerValue;
use App\Data\Database\Monitor\VariableList;
use App\Enums\DriverFeature;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\MonitorActionRejectedException;
use App\Exceptions\Database\UnsupportedFeatureException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Sql\MonitorMask;
use Closure;

/**
 * The server monitor (Phase 9C): what the driver reads, with secrets masked, and the two
 * actions, which make sure they hit the session the user saw.
 *
 * Callers must have authorized the user for the profile and the permission.
 */
final class ServerMonitorService
{
    public const MAX_SESSIONS = 1000;

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly DatabaseMetadataService $metadata,
        private readonly AuditLogger $audit,
        private readonly string $key,
    ) {}

    /**
     * Running sessions first, the longest-running on top; the server's own ones last.
     *
     * @return array{sessions: list<array{session: ServerSession, fingerprint: string, identity: string}>, truncated: bool, notice: string|null, stopUnavailable: string|null}
     *
     * @throws DatabaseDriverException
     */
    public function sessions(User $user, ConnectionProfile $profile): array
    {
        $driver = $this->driver($user, $profile);
        $list = $driver->serverSessions();
        $sessions = $list->sessions;
        usort($sessions, static fn (ServerSession $a, ServerSession $b): int => [$a->system, $b->active, $b->seconds ?? -1] <=> [$b->system, $a->active, $a->seconds ?? -1]);

        return [
            'sessions' => array_map(fn (ServerSession $session): array => [
                'session' => $this->masked($session),
                'fingerprint' => $this->fingerprint($session),
                'identity' => $this->identity($session),
            ], array_slice($sessions, 0, self::MAX_SESSIONS)),
            'truncated' => count($sessions) > self::MAX_SESSIONS,
            'notice' => $list->notice,
            'stopUnavailable' => $driver->stopQueryUnavailable(),
        ];
    }

    /**
     * @throws DatabaseDriverException
     */
    public function status(User $user, ConnectionProfile $profile): ServerStatus
    {
        $status = $this->driver($user, $profile)->serverStatus();

        return new ServerStatus(
            $status->version,
            $status->uptimeSeconds,
            $status->connections,
            $status->maxConnections,
            $status->counter,
            $status->counterLabel,
            $this->maskedValues($status->values),
            $status->notice,
        );
    }

    /**
     * @throws DatabaseDriverException
     */
    public function variables(User $user, ConnectionProfile $profile): VariableList
    {
        $list = $this->driver($user, $profile)->serverVariables();

        return new VariableList($this->maskedValues($list->variables), $list->notice);
    }

    /**
     * Stops the query the user saw: $fingerprint is the one sessions() gave with it. The
     * session could still start another query between this check and the stop; engines
     * offer nothing to close that gap.
     *
     * @throws DatabaseDriverException
     */
    public function stopQuery(User $user, ConnectionProfile $profile, string $id, string $fingerprint): void
    {
        $driver = $this->driver($user, $profile);
        $session = $this->target($driver, $id);

        if (! $session->active) {
            throw MonitorActionRejectedException::nothingRunning();
        }
        if (! hash_equals($this->fingerprint($session), $fingerprint)) {
            throw MonitorActionRejectedException::queryChanged();
        }

        $this->act('server.query_stopped', $user, $profile, $session, static fn (): bool => $driver->stopQuery($id));
    }

    /**
     * Ends the session the user saw: $identity is the one sessions() gave with it.
     *
     * @throws DatabaseDriverException
     */
    public function kill(User $user, ConnectionProfile $profile, string $id, string $identity): void
    {
        $driver = $this->driver($user, $profile);
        $session = $this->target($driver, $id);

        if (! hash_equals($this->identity($session), $identity)) {
            throw MonitorActionRejectedException::gone();
        }

        $this->act('server.session_killed', $user, $profile, $session, static fn (): bool => $driver->killSession($id));
    }

    /** The session as it is now, when it may be stopped. */
    private function target(ServerMonitorInterface $driver, string $id): ServerSession
    {
        foreach ($driver->serverSessions()->sessions as $session) {
            if ($session->id === $id) {
                return $session->system || $session->own ? throw MonitorActionRejectedException::protected() : $session;
            }
        }

        throw MonitorActionRejectedException::gone();
    }

    /**
     * Runs the action and audits it, also when the server refuses it.
     *
     * @param  Closure(): bool  $run
     *
     * @throws DatabaseDriverException
     */
    private function act(string $action, User $user, ConnectionProfile $profile, ServerSession $session, Closure $run): void
    {
        $refusal = null;

        try {
            $accepted = $run();
        } catch (DatabaseDriverException $refusal) {
            $accepted = false;
        }

        // Never the query: it may hold data or secrets.
        $this->audit->record($action, $user, [
            'connection_id' => $profile->id,
            'session' => $session->number,
            'session_user' => $session->user,
            'database' => $session->database,
            'accepted' => $accepted,
        ]);

        if (! $accepted) {
            throw $refusal ?? MonitorActionRejectedException::gone();
        }
    }

    /**
     * @throws DatabaseDriverException
     */
    private function driver(User $user, ConnectionProfile $profile): ServerMonitorInterface
    {
        $this->metadata->ensureConnected($user, $profile);
        $driver = $this->connections->connection($this->configs->fromProfile($profile));

        if (! $driver instanceof ServerMonitorInterface || ! $driver->capabilities()->supports(DriverFeature::ServerMonitoring)) {
            throw UnsupportedFeatureException::feature($profile->type, DriverFeature::ServerMonitoring);
        }

        return $driver;
    }

    /** Keyed, so that a guessed query cannot be tested against it. Of the unmasked text. */
    private function fingerprint(ServerSession $session): string
    {
        return hash_hmac('sha256', $this->identity($session)."\0".($session->query ?? ''), $this->key);
    }

    /**
     * Tells two sessions with the same id apart: some engines count from one again when
     * the server restarts. The host has the client's port on MySQL.
     */
    private function identity(ServerSession $session): string
    {
        return hash_hmac('sha256', implode("\0", [$session->id, $session->user ?? '', $session->host ?? '']), $this->key);
    }

    private function masked(ServerSession $session): ServerSession
    {
        return new ServerSession(
            $session->id,
            $session->number,
            $session->user,
            $session->host,
            $session->database,
            $session->program,
            $session->state,
            $session->active,
            $session->seconds,
            $session->blockedBy,
            $session->query === null ? null : MonitorMask::query($session->query),
            $session->system,
            $session->own,
        );
    }

    /**
     * @param  list<ServerValue>  $values
     * @return list<ServerValue>
     */
    private function maskedValues(array $values): array
    {
        return array_map(static fn (ServerValue $value): ServerValue => new ServerValue($value->name, MonitorMask::variable($value->name, $value->value)), $values);
    }
}
