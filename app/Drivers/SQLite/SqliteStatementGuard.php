<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

use App\Enums\DatabaseType;
use App\Exceptions\Database\QueryExecutionException;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;

/**
 * Rejects SQLite statements that would escape the allowed-directory file policy, and
 * statement batches that SQLite would otherwise silently truncate.
 *
 * - ATTACH DATABASE opens (or creates) an arbitrary file, e.g. the application database,
 *   or a new file under the web root that a later CREATE TABLE fills with a PHP payload.
 * - VACUUM … INTO writes a copy of the database to an arbitrary path.
 * - PDO compiles only the first statement of "SELECT 1; DELETE …" and ignores the rest
 *   without an error; MySQL and PostgreSQL reject batches, so SQLite does too.
 *
 * The scan follows SQLite's own lexical rules (sqlite3GetToken): '…' strings with ''
 * escapes, "…" / `…` / […] identifiers, -- and /* comments (an unterminated block
 * comment runs to the end), no backslash escapes. Keywords can never be quoted, so a
 * keyword token found outside those constructs is exactly what SQLite would parse.
 * load_extension() needs no check: PDO leaves extension loading disabled.
 */
final class SqliteStatementGuard
{
    /**
     * @throws QueryExecutionException
     */
    public static function assertAllowed(string $sql): void
    {
        // pdo_sqlite runs only the first statement and silently drops the rest. Count them
        // with the editor's splitter, which knows trigger bodies (BEGIN … END).
        if (count((new SqlSplitter(SqlDialect::for(DatabaseType::SQLite)))->split($sql)) > 1) {
            throw new QueryExecutionException('Only one SQL statement can be executed per call.');
        }

        $verb = null;

        foreach (self::tokens($sql) as $token) {
            if ($token === ';') {
                continue;
            }

            $word = strtoupper($token);

            if ($word === 'ATTACH') {
                throw new QueryExecutionException('ATTACH DATABASE is not allowed: SQLite connections are limited to their own database file.');
            }

            // The statement's verb, after any EXPLAIN [QUERY PLAN] prefix.
            if ($verb === null && ! in_array($word, ['EXPLAIN', 'QUERY', 'PLAN'], true)) {
                $verb = $word;
            }

            if ($word === 'INTO' && $verb === 'VACUUM') {
                throw new QueryExecutionException('VACUUM INTO is not allowed: it writes a copy of the database to another file.');
            }
        }
    }

    /**
     * Bare words and ';' outside strings, quoted identifiers and comments. Other
     * characters (operators, numbers' punctuation, whitespace) are skipped.
     *
     * @return list<string>
     */
    private static function tokens(string $sql): array
    {
        $tokens = [];
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($char === '-' && $next === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
            } elseif ($char === "'" || $char === '"' || $char === '`') {
                $i = self::skipQuoted($sql, $i, $char);
            } elseif ($char === '[') {
                $end = strpos($sql, ']', $i + 1);
                $i = $end === false ? $length : $end + 1;
            } elseif ($char === ';') {
                $tokens[] = ';';
                $i++;
            } elseif (ctype_alpha($char) || $char === '_' || ord($char) >= 0x80) {
                $start = $i;

                while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_' || $sql[$i] === '$' || ord($sql[$i]) >= 0x80)) {
                    $i++;
                }

                $tokens[] = substr($sql, $start, $i - $start);
            } else {
                $i++;
            }
        }

        return $tokens;
    }

    /**
     * Skip a quoted string or identifier; a doubled quote is an escaped quote.
     */
    private static function skipQuoted(string $sql, int $start, string $quote): int
    {
        $length = strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;

                    continue;
                }

                return $i + 1;
            }

            $i++;
        }

        return $length;
    }
}
