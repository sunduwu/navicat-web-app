<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use Closure;

/**
 * Where an engine tool connects for one backup or restore (Phase 9B): the address the
 * connection policy allowed, or the local end of an SSH tunnel opened for this run
 * alone. release() stops that tunnel; it may be called more than once.
 */
final class DatabaseEndpoint
{
    private ?Closure $release;

    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly ConnectionConfig $config,
        ?Closure $release = null,
    ) {
        $this->release = $release;
    }

    public function release(): void
    {
        $release = $this->release;
        $this->release = null;
        if ($release !== null) {
            $release();
        }
    }
}
