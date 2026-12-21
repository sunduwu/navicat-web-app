<?php

declare(strict_types=1);

namespace App\Exceptions\Backup;

use RuntimeException;

/**
 * A backup, restore or schedule request that cannot be done now, with a message for
 * the user (rendered as {"error": {"code", "message"}}).
 */
final class BackupRejectedException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
