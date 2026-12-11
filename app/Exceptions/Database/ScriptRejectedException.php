<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * An editor run or cancel request that cannot be carried out as asked (empty script,
 * too many statements, unknown database, unknown run…). Nothing was executed.
 */
class ScriptRejectedException extends DatabaseDriverException
{
    public function __construct(string $message, private readonly string $reason = 'script_rejected')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->reason;
    }
}
