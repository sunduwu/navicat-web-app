<?php

declare(strict_types=1);

namespace App\Data\Database\Monitor;

/**
 * One session of a database server, as the server monitor reads it.
 *
 * $query is the server's text, not masked yet: ServerMonitorService masks it before it
 * leaves the application.
 */
final readonly class ServerSession
{
    /**
     * @param  string  $id  What stopQuery() and killSession() take. It carries the session's
     *                      start time where the engine uses session numbers again.
     * @param  string  $number  What people see ("812").
     * @param  bool  $active  Whether it runs a query now ($query may be its last one).
     * @param  int|null  $seconds  How long it has been in its current state.
     * @param  list<string>  $blockedBy  Numbers of the sessions it waits for.
     * @param  bool  $system  A process of the server itself.
     * @param  bool  $own  The session that reads this list.
     */
    public function __construct(
        public string $id,
        public string $number,
        public ?string $user,
        public ?string $host,
        public ?string $database,
        public ?string $program,
        public string $state,
        public bool $active,
        public ?int $seconds,
        public array $blockedBy = [],
        public ?string $query = null,
        public bool $system = false,
        public bool $own = false,
    ) {}
}
