<?php

declare(strict_types=1);

namespace App\Exceptions\Export;

use RuntimeException;

/**
 * A request about an export that cannot be carried out. The message is for the user.
 */
final class ExportRejectedException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
