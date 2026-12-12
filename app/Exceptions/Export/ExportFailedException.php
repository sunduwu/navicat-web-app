<?php

declare(strict_types=1);

namespace App\Exceptions\Export;

use RuntimeException;

/**
 * An export cannot go on. The message is written for the user.
 */
final class ExportFailedException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
