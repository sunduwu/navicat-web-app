<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * A statement was cancelled because it exceeded its time limit. The connection itself
 * is still healthy (unlike ConnectionTimeoutException, raised while connecting).
 */
class QueryTimeoutException extends QueryExecutionException
{
    public function errorCode(): string
    {
        return 'query_timeout';
    }
}
