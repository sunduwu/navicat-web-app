<?php

declare(strict_types=1);

namespace App\Support\Sql;

/**
 * Masks password literals in SQL before it is stored (query history), so account
 * passwords typed into the editor are not kept in the application database:
 *
 * - MySQL/MariaDB: IDENTIFIED [WITH plugin] BY|AS '…', PASSWORD('…'),
 *   SET PASSWORD … = '…'
 * - PostgreSQL: [ENCRYPTED|UNENCRYPTED] PASSWORD '…' (CREATE/ALTER ROLE/USER)
 *
 * Best effort over the clauses engines actually use for credentials. It never changes
 * what is executed: the server runs the SQL as typed.
 */
final class SqlSecretRedactor
{
    public const MASK = "'********'";

    private const LITERAL = <<<'REGEX'
        (?:[EeNn]?'(?:[^'\\]|\\.|'')*'|"(?:[^"\\]|\\.|"")*")
        REGEX;

    public static function redact(string $sql): string
    {
        $literal = trim(self::LITERAL);
        $patterns = [
            // IDENTIFIED BY '…' / IDENTIFIED WITH plugin BY|AS '…' / BY PASSWORD '…'
            '/(\bIDENTIFIED\s+(?:WITH\s+\S+\s+)?(?:BY|AS)\s+(?:PASSWORD\s+)?)'.$literal.'/i',
            // PASSWORD('…'), OLD_PASSWORD('…')
            '/(\b(?:OLD_)?PASSWORD\s*\(\s*)'.$literal.'/i',
            // SET PASSWORD [FOR user] = '…'
            '/(\bSET\s+PASSWORD\b[^=;]*=\s*)'.$literal.'/i',
            // PostgreSQL: [ENCRYPTED] PASSWORD '…'
            '/(\bPASSWORD\s+)'.$literal.'/i',
        ];

        return preg_replace($patterns, '$1'.self::MASK, $sql) ?? $sql;
    }
}
