<?php

declare(strict_types=1);

namespace App\Exceptions\Import;

use RuntimeException;

/**
 * An import cannot go on. The message is written for the user.
 */
final class ImportFailedException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
