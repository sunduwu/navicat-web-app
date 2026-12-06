<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use Throwable;

/**
 * The engine rejected a statement (syntax error, constraint violation, permission denied…).
 */
class QueryExecutionException extends DatabaseDriverException
{
    /**
     * @param  string|null  $sqlState  Standard SQLSTATE when available, e.g. "42S02".
     * @param  string|null  $engineCode  Engine-specific error number, e.g. MySQL 1146.
     * @param  int|null  $position  1-based character offset of the error in the SQL, when the engine reports it.
     */
    public function __construct(
        string $message,
        public readonly ?string $sqlState = null,
        public readonly ?string $engineCode = null,
        public readonly ?int $position = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return 'query_failed';
    }
}
