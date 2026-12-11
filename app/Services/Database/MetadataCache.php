<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\ConnectionProfile;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * Short-lived cache of explorer metadata (CLAUDE.md §17 "metadata caching with
 * invalidation").
 *
 * Entries hold plain arrays (already presented, never credentials) and are keyed by:
 * - the user AND the profile, so nothing is shared between users;
 * - the profile's settings version, so editing a connection never serves metadata of
 *   the previous server or database;
 * - a per-profile generation, bumped by flush() when the user (re)connects or deletes
 *   the profile, which invalidates every entry of that profile at once.
 *
 * Callers must check authorization and the connected state BEFORE reading the cache.
 */
final class MetadataCache
{
    public function __construct(
        private readonly Cache $cache,
        private readonly DatabaseConnectionRegistry $registry,
        private readonly int $ttlSeconds,
    ) {}

    /**
     * @template TValue of array
     *
     * @param  list<string|null>  $key  Operation and its arguments, e.g. ['tables', 'shop', null].
     * @param  bool  $refresh  Skip the cached value and store a fresh one.
     * @param  Closure(): TValue  $resolve
     * @return TValue
     */
    public function remember(int $userId, ConnectionProfile $profile, array $key, bool $refresh, Closure $resolve): array
    {
        if ($this->ttlSeconds <= 0) {
            return $resolve();
        }

        $cacheKey = $this->key($userId, $profile, $key);

        if (! $refresh) {
            $cached = $this->cache->get($cacheKey);

            if (is_array($cached)) {
                /** @var TValue $cached */
                return $cached;
            }
        }

        $value = $resolve();
        $this->cache->put($cacheKey, $value, $this->ttlSeconds);

        return $value;
    }

    /**
     * Invalidate every cached entry of a profile for a user.
     */
    public function flush(int $userId, int $profileId): void
    {
        $this->cache->forever($this->generationKey($userId, $profileId), Str::random(16));
    }

    /**
     * Drop the generation marker of a deleted profile (its entries simply expire).
     */
    public function forget(int $userId, int $profileId): void
    {
        $this->cache->forget($this->generationKey($userId, $profileId));
    }

    /**
     * @param  list<string|null>  $key
     */
    private function key(int $userId, ConnectionProfile $profile, array $key): string
    {
        $generation = $this->cache->get($this->generationKey($userId, $profile->id));

        return sprintf(
            'dbstudio:metadata:%d:%d:%s',
            $userId,
            $profile->id,
            hash('sha256', (string) json_encode([
                $this->registry->settingsVersion($profile),
                is_string($generation) ? $generation : '',
                $key,
            ])),
        );
    }

    private function generationKey(int $userId, int $profileId): string
    {
        return sprintf('dbstudio:metadata-generation:%d:%d', $userId, $profileId);
    }
}
