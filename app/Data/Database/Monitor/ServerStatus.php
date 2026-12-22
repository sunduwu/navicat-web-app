<?php

declare(strict_types=1);

namespace App\Data\Database\Monitor;

/**
 * The server's headline figures and its status values. A figure the login may not read
 * is null.
 */
final readonly class ServerStatus
{
    /**
     * @param  float|null  $counter  Counts up since the server started; two reads give a rate.
     * @param  string  $counterLabel  The unit of that rate ("queries/s").
     * @param  list<ServerValue>  $values
     */
    public function __construct(
        public ?string $version,
        public ?int $uptimeSeconds,
        public ?int $connections,
        public ?int $maxConnections,
        public ?float $counter,
        public string $counterLabel,
        public array $values = [],
        public ?string $notice = null,
    ) {}
}
