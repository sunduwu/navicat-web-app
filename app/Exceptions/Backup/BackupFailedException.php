<?php

declare(strict_types=1);

namespace App\Exceptions\Backup;

use RuntimeException;

/**
 * A backup or restore failed for a reason that may be shown to the user as it is: the
 * message never holds a secret, a path or a raw driver error.
 */
final class BackupFailedException extends RuntimeException
{
    public function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
