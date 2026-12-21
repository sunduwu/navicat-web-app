<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;
use PDOException;

/**
 * Oracle connection errors by ORA code, in our words (Phase 8C, spec §2). The client's
 * own text can carry the connect descriptor, so it is never passed on.
 */
final class OracleErrorClassifier
{
    public static function oraCode(string $message): ?int
    {
        return preg_match('/\bORA-(\d{5})\b/', $message, $match) === 1 ? (int) $match[1] : null;
    }

    public static function connectException(PDOException $exception): DatabaseConnectionException
    {
        $code = self::oraCode($exception->getMessage());

        return match ($code) {
            1017 => new AuthenticationFailedException('Oracle refused the user name or password.'),
            28000 => new AuthenticationFailedException('The Oracle account is locked.'),
            28001 => new AuthenticationFailedException('The Oracle password has expired: change it with an Oracle client first.'),
            12514, 12505 => new ConnectionFailedException('The Oracle listener does not know this service or SID.'),
            12170 => new ConnectionTimeoutException('The Oracle server did not respond before the connection timeout.'),
            12541, 12543, 12545, 12560 => new ConnectionFailedException('The Oracle listener is not reachable at this host and port.'),
            null => new ConnectionFailedException('The connection to Oracle failed.'),
            default => new ConnectionFailedException(sprintf('The connection to Oracle failed (ORA-%05d).', $code)),
        };
    }
}
