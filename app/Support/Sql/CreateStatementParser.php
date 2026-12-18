<?php

declare(strict_types=1);

namespace App\Support\Sql;

use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * Proves that a text is exactly one CREATE statement of a view, materialized view,
 * procedure, function or trigger, and reads what it creates (CreateStatementHead).
 *
 * It lexes with the engine's rules (quotes, comments) instead of matching the raw text,
 * and only reads the head: the body is the engine's business. After the statement runs,
 * the object is read back from the catalog as well, so this is not the only check.
 */
final class CreateStatementParser
{
    private const EXPECTED = 'Expected one CREATE VIEW, PROCEDURE, FUNCTION or TRIGGER statement.';

    private string $sql = '';

    private int $length = 0;

    private int $pos = 0;

    /** End of the word read by the last peekWord(). */
    private int $after = 0;

    /**
     * @param  bool  $foldUnquoted  Unquoted names are lower-cased, as PostgreSQL stores them.
     */
    public function __construct(private readonly SqlDialect $dialect, private readonly bool $foldUnquoted = false) {}

    public static function for(DatabaseType $type): self
    {
        return new self(SqlDialect::for($type), in_array($type, [DatabaseType::PostgreSQL, DatabaseType::CockroachDB], true));
    }

    /**
     * @throws SchemaChangeRejectedException invalid_statement
     */
    public function parse(string $sql): CreateStatementHead
    {
        if ($this->dialect->delimiterCommand && preg_match('/^[ \t]*DELIMITER[ \t]+\S/im', $sql) === 1) {
            throw self::invalid('DELIMITER lines are a mysql client command; write the statement without them.');
        }

        $statements = (new SqlSplitter($this->dialect))->split($sql);

        if (count($statements) !== 1) {
            throw self::invalid($statements === [] ? 'There is no SQL statement.' : sprintf('Only one statement can be saved; this text has %d.', count($statements)));
        }

        $this->sql = $statements[0]->sql;
        $this->length = strlen($this->sql);
        $this->pos = 0;

        if (! $this->keyword('CREATE')) {
            throw self::invalid(self::EXPECTED);
        }

        $orReplace = false;

        if ($this->keyword('OR')) {
            // T-SQL: CREATE OR ALTER keeps the object (and its permissions) when it exists.
            if (! $this->keyword('REPLACE') && ! ($this->dialect->transactSql && $this->keyword('ALTER'))) {
                throw self::invalid(self::EXPECTED);
            }

            $orReplace = true;
        }

        $definer = null;
        $kind = null;

        while ($kind === null) {
            $word = $this->peekWord();

            switch ($word) {
                case 'ALGORITHM':
                    $this->require($this->dialect->backtickIdentifiers);
                    $this->pos = $this->after;
                    $this->expect('=');
                    $this->word() ?? throw self::invalid(self::EXPECTED);
                    break;
                case 'DEFINER':
                    $this->require($this->dialect->backtickIdentifiers);
                    $this->pos = $this->after;
                    $this->expect('=');
                    $definer = $this->definer();
                    break;
                case 'SQL':
                    $this->require($this->dialect->backtickIdentifiers);
                    $this->pos = $this->after;
                    $this->keyword('SECURITY') || throw self::invalid(self::EXPECTED);
                    $this->word() ?? throw self::invalid(self::EXPECTED);
                    break;
                case 'TEMP':
                case 'TEMPORARY':
                    throw self::invalid('Temporary objects cannot be saved: they only live in one session.');
                case 'RECURSIVE':
                    $this->pos = $this->after;
                    $this->keyword('VIEW') || throw self::invalid(self::EXPECTED);
                    $kind = DatabaseObjectType::View;
                    break;
                case 'MATERIALIZED':
                    $this->pos = $this->after;
                    $this->keyword('VIEW') || throw self::invalid(self::EXPECTED);
                    $kind = DatabaseObjectType::MaterializedView;
                    break;
                case 'CONSTRAINT':
                    $this->pos = $this->after;
                    $this->keyword('TRIGGER') || throw self::invalid(self::EXPECTED);
                    $kind = DatabaseObjectType::Trigger;
                    break;
                case 'VIEW':
                    $this->pos = $this->after;
                    $kind = DatabaseObjectType::View;
                    break;
                case 'PROC':
                    $this->require($this->dialect->transactSql);
                    $this->pos = $this->after;
                    $kind = DatabaseObjectType::Procedure;
                    break;
                case 'PROCEDURE':
                    $this->pos = $this->after;
                    $kind = DatabaseObjectType::Procedure;
                    break;
                case 'FUNCTION':
                    $this->pos = $this->after;
                    $kind = DatabaseObjectType::Function;
                    break;
                case 'TRIGGER':
                    $this->pos = $this->after;
                    $kind = DatabaseObjectType::Trigger;
                    break;
                default:
                    throw self::invalid(self::EXPECTED);
            }
        }

        if ($this->peekWord() === 'IF') {
            throw self::invalid('IF NOT EXISTS is not supported here: the editor decides whether the object is new.');
        }

        [$qualifier, $name, $nameStart, $nameEnd] = $this->qualifiedName();
        $tableQualifier = null;
        $table = null;

        if ($kind === DatabaseObjectType::Trigger) {
            // Skip the timing and events (BEFORE UPDATE OF a, b OR INSERT …) up to ON.
            while (true) {
                $this->skipTrivia();

                if ($this->pos >= $this->length) {
                    throw self::invalid('A trigger needs ON <table>.');
                }

                if ($this->peekWord() === 'ON') {
                    $this->pos = $this->after;

                    break;
                }

                $this->skipToken();
            }

            [$tableQualifier, $table] = $this->qualifiedName();
        }

        return new CreateStatementHead($this->sql, $kind, $qualifier, $name, $nameStart, $nameEnd, $orReplace, $definer, $tableQualifier, $table);
    }

    private static function invalid(string $message): SchemaChangeRejectedException
    {
        return new SchemaChangeRejectedException($message, 'invalid_statement');
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw self::invalid(self::EXPECTED);
        }
    }

    /**
     * Skips whitespace and comments. A MySQL or MariaDB executable comment is SQL, not a comment:
     * it is refused in the head, where it could change what the statement is.
     */
    private function skipTrivia(): void
    {
        while ($this->pos < $this->length) {
            $char = $this->sql[$this->pos];

            if (ctype_space($char)) {
                $this->pos++;
            } elseif ($this->startsWith('--') && (! $this->dialect->dashCommentNeedsSpace || $this->pos + 2 >= $this->length || ctype_space($this->sql[$this->pos + 2]))) {
                $this->skipLine();
            } elseif ($char === '#' && $this->dialect->hashComments) {
                $this->skipLine();
            } elseif ($this->startsWith('/*')) {
                if ($this->dialect->executableComments && ($this->startsWith('/*!') || $this->startsWith('/*+') || $this->startsWith('/*M!'))) {
                    throw self::invalid('Executable comments (/*! … */, /*M! … */) are not allowed before the object name.');
                }

                $this->skipBlockComment();
            } else {
                return;
            }
        }
    }

    private function startsWith(string $text): bool
    {
        return substr_compare($this->sql, $text, $this->pos, strlen($text)) === 0;
    }

    private function skipLine(): void
    {
        $end = strpos($this->sql, "\n", $this->pos);
        $this->pos = $end === false ? $this->length : $end + 1;
    }

    private function skipBlockComment(): void
    {
        $depth = 0;

        while ($this->pos < $this->length) {
            if ($this->startsWith('/*')) {
                $depth = $this->dialect->nestedBlockComments ? $depth + 1 : 1;
                $this->pos += 2;
            } elseif ($this->startsWith('*/')) {
                $this->pos += 2;

                if (--$depth <= 0) {
                    return;
                }
            } else {
                $this->pos++;
            }
        }
    }

    /**
     * The next bare word, upper-cased, without consuming it ($this->after is its end).
     */
    private function peekWord(): ?string
    {
        $this->skipTrivia();

        if (preg_match('/\G[A-Za-z_][A-Za-z0-9_$]*/', $this->sql, $match, 0, $this->pos) !== 1) {
            return null;
        }

        $this->after = $this->pos + strlen($match[0]);

        return strtoupper($match[0]);
    }

    private function keyword(string $word): bool
    {
        if ($this->peekWord() !== $word) {
            return false;
        }

        $this->pos = $this->after;

        return true;
    }

    private function word(): ?string
    {
        $word = $this->peekWord();

        if ($word !== null) {
            $this->pos = $this->after;
        }

        return $word;
    }

    private function expect(string $punctuation): void
    {
        $this->skipTrivia();

        if (! $this->startsWith($punctuation)) {
            throw self::invalid(self::EXPECTED);
        }

        $this->pos += strlen($punctuation);
    }

    /**
     * MySQL DEFINER = user: CURRENT_USER[()], or name@host with each part a word, a
     * quoted identifier or a string.
     */
    private function definer(): string
    {
        if ($this->peekWord() === 'CURRENT_USER') {
            $this->pos = $this->after;
            $this->skipTrivia();

            if ($this->startsWith('()')) {
                $this->pos += 2;
            }

            return 'CURRENT_USER';
        }

        $this->skipTrivia();
        $start = $this->pos;
        $this->userPart();

        if ($this->pos < $this->length && $this->sql[$this->pos] === '@') {
            $this->pos++;
            $this->userPart();
        }

        return substr($this->sql, $start, $this->pos - $start);
    }

    private function userPart(): void
    {
        if ($this->pos < $this->length && in_array($this->sql[$this->pos], ["'", '"', '`'], true)) {
            $this->quoted($this->sql[$this->pos]);

            return;
        }

        if (preg_match('/\G[A-Za-z0-9_$.%-]+/', $this->sql, $match, 0, $this->pos) !== 1) {
            throw self::invalid('The DEFINER clause could not be read.');
        }

        $this->pos += strlen($match[0]);
    }

    /**
     * Reads a quoted run starting at $this->pos (doubled quote = escaped quote).
     */
    private function quoted(string $quote): string
    {
        $close = $quote === '[' ? ']' : $quote;
        $value = '';
        $this->pos++;

        while ($this->pos < $this->length) {
            $char = $this->sql[$this->pos];

            if ($char === '\\' && $quote === "'" && $this->dialect->backslashEscapes && $this->pos + 1 < $this->length) {
                $value .= $this->sql[$this->pos + 1];
                $this->pos += 2;

                continue;
            }

            if ($char === $close) {
                // ]] is an escaped ] in T-SQL; SQLite's [name] has no escape.
                if (($close !== ']' || $this->dialect->transactSql) && $this->pos + 1 < $this->length && $this->sql[$this->pos + 1] === $close) {
                    $value .= $close;
                    $this->pos += 2;

                    continue;
                }

                $this->pos++;

                return $value;
            }

            $value .= $char;
            $this->pos++;
        }

        throw self::invalid('A quoted name is not closed.');
    }

    /**
     * One identifier: a bare word or a quoted name.
     *
     * @return array{string, int, int} Name, start and end offsets.
     */
    private function identifier(): array
    {
        $this->skipTrivia();
        $start = $this->pos;
        $char = $this->sql[$this->pos] ?? '';

        if ($char === '"' || ($char === '`' && $this->dialect->backtickIdentifiers) || ($char === '[' && $this->dialect->bracketIdentifiers)) {
            $name = $this->quoted($char);
        } elseif (preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $this->sql, $match, 0, $this->pos) === 1) {
            $name = $match[0];
            $this->pos += strlen($name);

            if ($this->foldUnquoted) {
                $name = strtolower($name);
            }
        } else {
            throw self::invalid('The object name could not be read.');
        }

        if ($name === '') {
            throw self::invalid('The object name is empty.');
        }

        return [$name, $start, $this->pos];
    }

    /**
     * [qualifier.]name
     *
     * @return array{?string, string, int, int}
     */
    private function qualifiedName(): array
    {
        [$first, $start, $end] = $this->identifier();
        $this->skipTrivia();

        if ($this->pos < $this->length && $this->sql[$this->pos] === '.') {
            $this->pos++;
            [$second, , $end] = $this->identifier();
            $this->skipTrivia();

            if ($this->pos < $this->length && $this->sql[$this->pos] === '.') {
                throw self::invalid('Write the name as schema.name or name.');
            }

            return [$first, $second, $start, $end];
        }

        return [null, $first, $start, $end];
    }

    /**
     * Skips one token of a trigger's timing and events: a word, a quoted name, or one
     * punctuation character.
     */
    private function skipToken(): void
    {
        $char = $this->sql[$this->pos];

        if ($char === '"' || $char === "'" || ($char === '`' && $this->dialect->backtickIdentifiers) || ($char === '[' && $this->dialect->bracketIdentifiers)) {
            $this->quoted($char);
        } elseif (preg_match('/\G[A-Za-z0-9_$]+/', $this->sql, $match, 0, $this->pos) === 1) {
            $this->pos += strlen($match[0]);
        } else {
            $this->pos++;
        }
    }
}
