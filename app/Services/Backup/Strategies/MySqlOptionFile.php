<?php

declare(strict_types=1);

namespace App\Services\Backup\Strategies;

use App\Exceptions\Backup\BackupFailedException;
use SensitiveParameter;

/**
 * The [client] option file mysqldump and mysql read their login from (never the
 * command line). Values are written so the clients' own parser reads them back exactly:
 * parse() follows that parser (comments, quotes, escapes), and build() only writes a
 * value that parse() returns unchanged.
 */
final class MySqlOptionFile
{
    /**
     * @param  array<string, string>  $options
     *
     * @throws BackupFailedException when a value cannot be written so it reads back the same
     */
    public static function build(#[SensitiveParameter] array $options): string
    {
        $lines = ['[client]'];
        foreach ($options as $name => $value) {
            $lines[] = $name.'='.self::encode($name, $value);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Reads an option file the way the MySQL and MariaDB clients do.
     *
     * @return array<string, string>
     */
    public static function parse(#[SensitiveParameter] string $contents): array
    {
        $options = [];
        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $line = self::removeEndComment($line);
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '[' || $trimmed[0] === ';') {
                continue;
            }
            $equals = strpos($line, '=');
            if ($equals === false) {
                $options[trim($line)] = '';

                continue;
            }
            $options[trim(substr($line, 0, $equals))] = self::unquote(substr($line, $equals + 1));
        }

        return $options;
    }

    private static function encode(string $name, #[SensitiveParameter] string $value): string
    {
        $escaped = strtr($value, ['\\' => '\\\\', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\x08" => '\\b']);
        // Spaces at either end are trimmed by the parser: they are written as \s.
        $escaped = (string) preg_replace_callback('/^ +| +$/', static fn (array $m): string => str_repeat('\\s', strlen($m[0])), $escaped);

        foreach (["'".$escaped."'", '"'.$escaped.'"', $escaped] as $candidate) {
            if ((self::parse('x='.$candidate)['x'] ?? null) === $value) {
                return $candidate;
            }
        }

        throw new BackupFailedException(
            'password_unsupported',
            sprintf('The saved %s cannot be given to mysqldump (it holds both kinds of quotes and “#”).', $name === 'password' ? 'password' : $name),
        );
    }

    private static function removeEndComment(string $line): string
    {
        $quote = null;
        $escape = false;
        $length = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];
            if (($char === "'" || $char === '"') && ! $escape) {
                if ($quote === null) {
                    $quote = $char;
                } elseif ($quote === $char) {
                    $quote = null;
                }
            }
            if ($quote === null && $char === '#') {
                return substr($line, 0, $i);
            }
            $escape = $quote !== null && $char === '\\' && ! $escape;
        }

        return $line;
    }

    private static function unquote(string $value): string
    {
        $value = trim($value, " \t\n\r\v\f");
        $length = strlen($value);
        if ($length > 1 && ($value[0] === '"' || $value[0] === "'") && $value[0] === $value[$length - 1]) {
            $value = substr($value, 1, -1);
            $length -= 2;
        }

        $out = '';
        for ($i = 0; $i < $length; $i++) {
            if ($value[$i] === '\\' && $i !== $length - 1) {
                $next = $value[++$i];
                $out .= match ($next) {
                    'n' => "\n",
                    't' => "\t",
                    'r' => "\r",
                    'b' => "\x08",
                    's' => ' ',
                    '\\' => '\\',
                    default => '\\'.$next,
                };

                continue;
            }
            $out .= $value[$i];
        }

        return $out;
    }
}
