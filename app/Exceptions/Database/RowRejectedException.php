<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * The engine refused a row because of its values (a duplicate, a value out of range, a
 * missing parent…). Never thrown for a problem of the server or the session: a lock
 * timeout, a deadlock or a lost connection fails the import instead.
 */
final class RowRejectedException extends QueryExecutionException
{
    public function errorCode(): string
    {
        return 'row_rejected';
    }
}
