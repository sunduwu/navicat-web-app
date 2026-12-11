<?php

declare(strict_types=1);

namespace App\Services\Database;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Editor runs in progress, shared between requests through the cache: the request that
 * runs a script records the server session it uses, and a cancel request (a different
 * PHP worker) reads it from here. Entries are keyed by user and the client's run id, so
 * a user can only reach their own runs; the session id never comes from the client.
 */
final class QueryRunRegistry
{
    private const TTL_SECONDS = 7200;

    public function __construct(private readonly Cache $cache) {}

    /**
     * @return bool False when this run id is already in use.
     */
    public function start(int $userId, string $runId, int $profileId, ?string $database, ?string $sessionId): bool
    {
        return $this->cache->add($this->key($userId, $runId), [
            'profile' => $profileId,
            'database' => $database,
            'session' => $sessionId,
            'cancelled' => false,
        ], self::TTL_SECONDS);
    }

    /**
     * @return array{profile: int, database: string|null, session: string|null, cancelled: bool}|null
     */
    public function get(int $userId, string $runId): ?array
    {
        $entry = $this->cache->get($this->key($userId, $runId));

        if (! is_array($entry) || ! is_int($entry['profile'] ?? null)) {
            return null;
        }

        return [
            'profile' => $entry['profile'],
            'database' => is_string($entry['database'] ?? null) ? $entry['database'] : null,
            'session' => is_string($entry['session'] ?? null) ? $entry['session'] : null,
            'cancelled' => ($entry['cancelled'] ?? false) === true,
        ];
    }

    public function markCancelled(int $userId, string $runId): void
    {
        $entry = $this->get($userId, $runId);

        if ($entry !== null) {
            $this->cache->put($this->key($userId, $runId), ['cancelled' => true] + $entry, self::TTL_SECONDS);
        }
    }

    public function isCancelled(int $userId, string $runId): bool
    {
        return $this->get($userId, $runId)['cancelled'] ?? false;
    }

    public function finish(int $userId, string $runId): void
    {
        $this->cache->forget($this->key($userId, $runId));
    }

    private function key(int $userId, string $runId): string
    {
        return 'dbstudio:query-run:'.$userId.':'.$runId;
    }
}
