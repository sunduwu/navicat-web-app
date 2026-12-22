<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * Stop Query or Kill Session was refused: nothing was stopped.
 */
class MonitorActionRejectedException extends DatabaseDriverException
{
    public function __construct(string $message, private readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function gone(): self
    {
        return new self('This session has already ended.', 'session_gone');
    }

    public static function queryChanged(): self
    {
        return new self('This session now runs another query. Nothing was stopped.', 'query_changed');
    }

    public static function nothingRunning(): self
    {
        return new self('This session runs no query now.', 'nothing_running');
    }

    public static function protected(): self
    {
        return new self('This session belongs to the server or to this monitor and cannot be stopped.', 'session_protected');
    }

    public function errorCode(): string
    {
        return $this->reason;
    }
}
