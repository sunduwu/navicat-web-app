<?php

declare(strict_types=1);

namespace App\Data\Database\Monitor;

final readonly class SessionList
{
    /**
     * @param  list<ServerSession>  $sessions
     * @param  string|null  $notice  Why the list may be incomplete, for the user.
     */
    public function __construct(public array $sessions, public ?string $notice = null) {}
}
