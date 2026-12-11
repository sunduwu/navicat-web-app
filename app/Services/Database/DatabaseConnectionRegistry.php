<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Connection\ConnectionState;
use App\Enums\ConnectionStatus;
use App\Models\ConnectionProfile;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Tracks which saved profiles each user is connected to.
 *
 * PHP cannot keep a database connection open between HTTP requests, so "connected" is
 * a per-user session state: the server verified the credentials and the user has not
 * disconnected or been idle longer than the configured limit. Every later request
 * reopens the real connection lazily through DatabaseConnectionManager.
 *
 * The state is keyed by user AND profile, and bound to a hash of the profile's
 * connection settings: editing them disconnects it. Nothing secret is stored.
 */
final class DatabaseConnectionRegistry
{
    private readonly Closure $clock;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $clock
     */
    public function __construct(
        private readonly Cache $cache,
        private readonly int $idleMinutes,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    public function markConnected(int $userId, ConnectionProfile $profile, ?string $serverVersion, bool $encrypted): ConnectionState
    {
        $now = ($this->clock)();

        $this->put($userId, $profile->id, [
            'version' => $this->settingsVersion($profile),
            'connectedAt' => $now->format(DATE_ATOM),
            'lastActivityAt' => $now->format(DATE_ATOM),
            'serverVersion' => $serverVersion,
            'encrypted' => $encrypted,
        ]);

        return $this->state($userId, $profile);
    }

    public function markDisconnected(int $userId, int $profileId): void
    {
        $this->cache->forget($this->key($userId, $profileId));

        $index = $this->index($userId);
        unset($index[$profileId]);
        $this->cache->put($this->indexKey($userId), $index, $this->ttl());
    }

    /**
     * Forget every connection of a user (logout, deactivation).
     */
    public function forgetUser(int $userId): void
    {
        foreach (array_keys($this->index($userId)) as $profileId) {
            $this->cache->forget($this->key($userId, $profileId));
        }

        $this->cache->forget($this->indexKey($userId));
    }

    public function state(int $userId, ConnectionProfile $profile): ConnectionState
    {
        $entry = $this->entry($userId, $profile);

        if ($entry === null) {
            return ConnectionState::disconnected();
        }

        return new ConnectionState(
            ConnectionStatus::Connected,
            new DateTimeImmutable($entry['connectedAt']),
            new DateTimeImmutable($entry['lastActivityAt']),
            $entry['serverVersion'],
            $entry['encrypted'],
        );
    }

    public function isConnected(int $userId, ConnectionProfile $profile): bool
    {
        return $this->entry($userId, $profile) !== null;
    }

    /**
     * Record activity on a connected profile, extending its idle window.
     */
    public function touch(int $userId, ConnectionProfile $profile): void
    {
        $entry = $this->entry($userId, $profile);

        if ($entry !== null) {
            $entry['lastActivityAt'] = ($this->clock)()->format(DATE_ATOM);
            $this->put($userId, $profile->id, $entry);
        }
    }

    /**
     * @return array{version: string, connectedAt: string, lastActivityAt: string, serverVersion: string|null, encrypted: bool}|null
     */
    private function entry(int $userId, ConnectionProfile $profile): ?array
    {
        $entry = $this->cache->get($this->key($userId, $profile->id));

        if (! is_array($entry) || ! isset($entry['version'], $entry['connectedAt'], $entry['lastActivityAt'])) {
            return null;
        }

        if ($entry['version'] !== $this->settingsVersion($profile)) {
            // The profile was edited since connecting: the old session is void.
            $this->markDisconnected($userId, $profile->id);

            return null;
        }

        return [
            'version' => (string) $entry['version'],
            'connectedAt' => (string) $entry['connectedAt'],
            'lastActivityAt' => (string) $entry['lastActivityAt'],
            'serverVersion' => is_string($entry['serverVersion'] ?? null) ? $entry['serverVersion'] : null,
            'encrypted' => (bool) ($entry['encrypted'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function put(int $userId, int $profileId, array $entry): void
    {
        $this->cache->put($this->key($userId, $profileId), $entry, $this->ttl());

        $index = $this->index($userId);
        $index[$profileId] = true;
        $this->cache->put($this->indexKey($userId), $index, $this->ttl());
    }

    /**
     * @return array<int, true>
     */
    private function index(int $userId): array
    {
        $index = $this->cache->get($this->indexKey($userId));

        return is_array($index) ? array_filter($index, static fn ($value): bool => $value === true) : [];
    }

    /**
     * Hash of every setting that affects the connection (the password through its
     * ciphertext, which changes whenever the password is replaced). Also keys the
     * metadata cache, so editing a profile never serves metadata of the old server.
     */
    public function settingsVersion(ConnectionProfile $profile): string
    {
        $attributes = $profile->getAttributes();

        return hash('sha256', implode("\0", array_map(
            static fn (string $key): string => is_scalar($attributes[$key] ?? null) ? (string) $attributes[$key] : '',
            ['type', 'host', 'port', 'username', 'password', 'database', 'file_path', 'ssl_mode', 'connect_timeout', 'query_timeout'],
        )));
    }

    private function ttl(): int
    {
        return max(1, $this->idleMinutes) * 60;
    }

    private function key(int $userId, int $profileId): string
    {
        return sprintf('dbstudio:connection-state:%d:%d', $userId, $profileId);
    }

    private function indexKey(int $userId): string
    {
        return sprintf('dbstudio:connection-state:%d', $userId);
    }
}
