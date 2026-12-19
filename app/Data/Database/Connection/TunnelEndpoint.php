<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

/**
 * Where a driver connects when the database is reached through an SSH tunnel: the
 * tunnel's local end. The config's host and port stay those of the database (as the
 * SSH server sees it), for TLS name checks and messages.
 */
final class TunnelEndpoint
{
    public function __construct(
        public readonly string $address,
        public readonly int $port,
    ) {}
}
