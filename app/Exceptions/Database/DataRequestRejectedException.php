<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * A table data request that cannot be carried out as asked (unknown table, edits the
 * table does not allow, invalid changes…). Nothing was changed.
 */
class DataRequestRejectedException extends DatabaseDriverException
{
    public function __construct(string $message, private readonly string $reason = 'data_request_rejected')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->reason;
    }
}
