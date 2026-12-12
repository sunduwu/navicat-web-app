<?php

declare(strict_types=1);

namespace App\Support\Sql;

use RuntimeException;

/**
 * Writes a PostgreSQL statement that has no bindings so that PDO sends it with the same
 * meaning. PDO looks for "?" and ":name" placeholders itself and, before PHP 8.4, does
 * not know dollar quotes, nested comments or strings that end in a backslash: it would
 * put "$1" into a function body, or refuse the jsonb operators and array slices.
 *
 * The statement stays a prepared one, so the server still refuses a second command. A
 * misread quote can only end in a server error, never in two statements.
 *
 * - "?" becomes "??", which PDO sends as "?". A "??" in code is kept: it was the
 *   documented way to write "?", and no PostgreSQL operator has that name.
 * - ":name" (an array slice) becomes ": name".
 * - $tag$…$tag$ becomes the same value as E'…'. Line breaks stay where they are.
 * - Other strings, quoted names and comments are left alone, as PDO leaves them alone.
 */
final class PdoPlaceholderEscaper
{
    private const TOKENS = <<<'REGEX'
        ~
          (?<escape> [eE]'(?:[^'\\]++|\\.|'')*+(?:'|\z) )
        | (?<word> [A-Za-z0-9_\x80-\xff][A-Za-z0-9_\$\x80-\xff]*+ )
        | (?<string> '(?:[^']++|'')*+(?:'|\z) )
        | (?<name> "(?:[^"]++|"")*+(?:"|\z) )
        | (?<line> --[^\r\n]*+ )
        | (?<block> /\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&block))*+(?:\*/|\z) )
        | \$(?<tag>(?:[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)?)\$(?<body>(?:[^$]++|\$(?!\k<tag>\$))*+)\$\k<tag>\$
        | (?<question> \?++ )
        | (?<cast> ::++ )
        | (?<colon> :(?=[A-Za-z0-9_]) )
        ~xs
        REGEX;

    public static function escape(string $sql): string
    {
        if (preg_match('/\?|(?<!:):[A-Za-z0-9_]/', $sql) !== 1) {
            return $sql;
        }

        $escaped = preg_replace_callback(self::TOKENS, self::token(...), $sql, flags: PREG_UNMATCHED_AS_NULL);

        return $escaped ?? throw new RuntimeException('The statement could not be read: '.preg_last_error_msg());
    }

    /**
     * @param  array<int|string, string|null>  $match
     */
    private static function token(array $match): string
    {
        $text = (string) $match[0];

        return match (true) {
            isset($match['body']) => self::escapeString($match['body']),
            // PDO reads \' as an escaped quote; the server does not.
            isset($match['string']) && preg_match("/(?<!\\\\)(?:\\\\\\\\)*\\\\'/", $text) === 1 => self::escapeString(str_replace("''", "'", substr($text, 1, -1))),
            isset($match['block']) && strpos($text, '/*', 2) !== false => '/*'.strtr(substr($text, 2, -2), '/*?:\'"', '      ').'*/',
            isset($match['question']) => strlen($text) % 2 === 0 ? $text : $text.'?',
            isset($match['colon']) => ': ',
            default => $text,
        };
    }

    /**
     * The leading space keeps the E apart from a word just before the quote.
     */
    private static function escapeString(string $value): string
    {
        return " E'".strtr($value, ['\\' => '\\\\', "'" => "''"])."'";
    }
}
