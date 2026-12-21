<?php

declare(strict_types=1);

namespace App\Support\Sql;

/**
 * Splits a SQL script into statements, using one engine's lexical rules (SqlDialect).
 *
 * This is a lexer, not a parser: it knows quotes, comments, the mysql client's
 * DELIMITER command and the bodies that contain semicolons (BEGIN … END of routines and
 * triggers, PostgreSQL dollar quotes). It decides where statements end, nothing else:
 * it is never used to judge whether a statement is safe to run.
 *
 * Leading comments and surrounding whitespace are left out of each statement. A chunk
 * that holds only comments is not a statement. Unterminated quotes and comments run to
 * the end of the script; the server then reports the error.
 */
final class SqlSplitter
{
    /** Object kinds a CREATE statement names; the first one found decides the kind. */
    private const OBJECT_KINDS = [
        'TABLE', 'VIEW', 'INDEX', 'SEQUENCE', 'DATABASE', 'SCHEMA', 'USER', 'ROLE', 'TYPE', 'DOMAIN',
        'EXTENSION', 'SERVER', 'TABLESPACE', 'PROCEDURE', 'FUNCTION', 'TRIGGER', 'EVENT', 'RULE', 'POLICY', 'PACKAGE',
    ];

    /** Words that begin (or are part of) a routine body which is one simple statement. */
    private const SIMPLE_BODY = ['RETURN', 'SET', 'SELECT', 'CALL', 'DO', 'DROP', 'ALTER', 'TRUNCATE', 'FROM', 'INTO', 'VALUES', 'WITH', 'EXECUTE', 'PREPARE', 'SIGNAL'];

    /** Words after which a new statement begins inside a body. */
    private const STATEMENT_OPENERS = ['THEN', 'ELSE', 'DO', 'LOOP', 'BEGIN', 'REPEAT'];

    /** Words after END that close something other than BEGIN (CASE closes a CASE). */
    private const END_QUALIFIERS = ['IF', 'LOOP', 'WHILE', 'REPEAT', 'CASE', 'FOR'];

    private string $sql = '';

    private int $length = 0;

    /** @var list<int> Byte offset of the first character of each line. */
    private array $lineStarts = [];

    /** @var list<SqlStatement> */
    private array $statements = [];

    private ?int $contentStart = null;

    private int $contentEnd = 0;

    /** @var list<string> Upper-cased leading words of the current statement. */
    private array $words = [];

    private int $depth = 0;

    private string $previous = '';

    /** The last word read, upper-cased ('' when the last token was not a word). */
    private string $lastWord = '';

    /** The control statement that is the whole body of a MySQL routine or trigger (IF … END IF). */
    private ?string $bodyOpener = null;

    private int $bodyOpenerDepth = 0;

    /** Whether the body of a compound object has begun with something else. */
    private bool $bodyStarted = false;

    private string $delimiter = ';';

    public function __construct(private readonly SqlDialect $dialect) {}

    /**
     * @return list<SqlStatement>
     */
    public function split(string $sql): array
    {
        return $this->scan($sql, ';', true)['statements'];
    }

    /**
     * The statements of the start of a longer script: only those whose delimiter is in
     * $buffer, and a DELIMITER command only once its line end is there. Lines and columns
     * count from the start of $buffer.
     *
     * @param  string  $delimiter  In force where $buffer starts.
     * @param  bool  $final  $buffer is the end of the script: the rest is a statement too.
     * @return array{statements: list<SqlStatement>, consumed: int, delimiter: string} Bytes
     *                                                                                 of $buffer the statements took, and the delimiter in force after them.
     */
    public function splitPart(string $buffer, string $delimiter, bool $final = false): array
    {
        return $this->scan($buffer, $delimiter, $final);
    }

    /**
     * @return array{statements: list<SqlStatement>, consumed: int, delimiter: string}
     */
    private function scan(string $sql, string $delimiter, bool $final): array
    {
        $this->sql = $sql;
        $this->length = strlen($sql);
        $this->lineStarts = [0];
        $this->statements = [];
        $this->reset();

        for ($offset = strpos($sql, "\n"); $offset !== false; $offset = strpos($sql, "\n", $offset + 1)) {
            $this->lineStarts[] = $offset + 1;
        }

        $this->delimiter = $delimiter;
        $consumed = 0;
        $i = 0;

        while ($i < $this->length) {
            $char = $sql[$i];

            if ($this->dialect->delimiterCommand && $this->contentStart === null
                && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[^\r\n]*/i', $sql, $match, 0, $i) === 1) {
                if (! $final && $i + strlen($match[0]) >= $this->length) {
                    break; // its line may go on
                }

                $this->delimiter = $match[1];
                $i += strlen($match[0]);
                $consumed = $i;

                continue;
            }

            if (ctype_space($char)) {
                $i++;

                continue;
            }

            if ($this->dialect->goBatches) {
                if (($char === 'G' || $char === 'g') && $this->atLineStart($i)
                    && preg_match('/\GGO(?:[ \t]+(\d+))?[ \t]*(?:--[^\r\n]*)?(?=\r?\n|$)/i', $sql, $match, 0, $i) === 1) {
                    if (! $final && $i + strlen($match[0]) >= $this->length) {
                        break; // its line may go on
                    }

                    $this->emitBatch(isset($match[1]) ? (int) $match[1] : 1);
                    $i += strlen($match[0]);
                    $consumed = $i;

                    continue;
                }

                $i = $this->token($i);

                continue;
            }

            if ($this->dialect->slashTerminatedUnits && $char === '/' && $this->atLineStart($i)
                && preg_match('/\G\/[ \t]*(?=\r?\n|$)/', $sql, $match, 0, $i) === 1) {
                if (! $final && $i + strlen($match[0]) >= $this->length) {
                    break; // its line may go on
                }

                $this->emit();
                $i += strlen($match[0]);
                $consumed = $i;

                continue;
            }

            if (($this->depth === 0 || $this->delimiter !== ';') && substr_compare($sql, $this->delimiter, $i, strlen($this->delimiter)) === 0) {
                if ($this->inPlsqlUnit()) {
                    // Part of the unit: it ends at a "/" line or at the end of the script.
                    $this->content($i, $i + 1, ';');
                    $i++;

                    continue;
                }

                $this->emit();
                $i += strlen($this->delimiter);
                $consumed = $i;

                continue;
            }

            $i = $this->token($i);
        }

        if ($final) {
            $this->emit();
            $consumed = $this->length;
        }

        $statements = $this->statements;
        $this->statements = [];
        $this->sql = '';

        return ['statements' => $statements, 'consumed' => $consumed, 'delimiter' => $this->delimiter];
    }

    /**
     * The statement to run for a cursor position: the one containing it, else the last
     * one before it, else the first one.
     *
     * @param  list<SqlStatement>  $statements
     */
    public static function statementAt(array $statements, int $line, int $column): ?SqlStatement
    {
        $before = null;

        foreach ($statements as $statement) {
            if ($statement->contains($line, $column)) {
                return $statement;
            }

            if ($statement->endsBefore($line, $column)) {
                $before = $statement;
            }
        }

        return $before ?? $statements[0] ?? null;
    }

    /**
     * The first words of a statement, upper-cased, skipping comments ("BEGIN", "START",
     * "TRANSACTION"…). Stops at the first token that is not a word.
     *
     * @return list<string>
     */
    public function leadingWords(string $sql, int $count): array
    {
        $words = [];
        $length = strlen($sql);
        $i = 0;

        while ($i < $length && count($words) < $count) {
            if (ctype_space($sql[$i])) {
                $i++;
            } elseif ($this->isLineComment($sql, $i)) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
            } elseif (str_starts_with(substr($sql, $i, 2), '/*') && ! $this->isExecutableComment($sql, $i)) {
                $i = $this->blockCommentEnd($sql, $i);
            } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_$]*/', $sql, $match, 0, $i) === 1) {
                $words[] = strtoupper($match[0]);
                $i += strlen($match[0]);
            } else {
                break;
            }
        }

        return $words;
    }

    /**
     * Consume one token starting at $i (not whitespace, not the delimiter).
     */
    private function token(int $i): int
    {
        $sql = $this->sql;
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if ($this->isLineComment($sql, $i)) {
            $end = strpos($sql, "\n", $i);

            return $end === false ? $this->length : $end;
        }

        if ($char === '/' && $next === '*') {
            $end = $this->blockCommentEnd($sql, $i);

            if ($this->isExecutableComment($sql, $i)) {
                $this->content($i, $end, '/');
            }

            return $end;
        }

        if ($this->dialect->qQuotes && preg_match("/\\G[Nn]?[Qq]'(.)/s", $sql, $match, 0, $i) === 1 && ! $this->isIdentifierChar($sql[$i - 1] ?? ' ')) {
            $closer = ['[' => ']', '{' => '}', '<' => '>', '(' => ')'][$match[1]] ?? $match[1];
            $closing = strpos($sql, $closer."'", $i + strlen($match[0]));
            $end = $closing === false ? $this->length : $closing + 2;
            $this->content($i, $end, "'");

            return $end;
        }

        $close = match (true) {
            $char === "'" => "'",
            $char === '"' => '"',
            $char === '`' && $this->dialect->backtickIdentifiers => '`',
            $char === '[' && $this->dialect->bracketIdentifiers => ']',
            default => null,
        };

        if ($close !== null) {
            $escapes = $char !== '`' && $char !== '[' && ($this->dialect->backslashEscapes
                || ($char === "'" && $this->dialect->escapeStrings && $this->hasEscapePrefix($i)));
            $end = $this->quotedEnd($i, $close, $escapes);
            $this->content($i, $end, $close);

            return $end;
        }

        if ($char === '$' && $this->dialect->dollarQuotes && ! $this->isIdentifierChar($sql[$i - 1] ?? ' ')
            && preg_match('/\G\$([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)?\$/', $sql, $match, 0, $i) === 1) {
            $tag = $match[0];
            $closing = strpos($sql, $tag, $i + strlen($tag));
            $end = $closing === false ? $this->length : $closing + strlen($tag);
            $this->content($i, $end, '$');

            return $end;
        }

        if (preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $sql, $match, 0, $i) === 1) {
            // A custom delimiter may hold word characters ("END$$"): the word stops there.
            $cut = strpos($match[0], $this->delimiter, 1);
            $word = $cut === false ? $match[0] : substr($match[0], 0, $cut);
            $end = $i + strlen($word);
            $previous = $this->previous;
            $lastWord = $this->lastWord;
            $this->content($i, $end, 'w');
            $this->lastWord = strtoupper($word);

            // END IF, END CASE… are read as one token: the statement reaches to its end.
            return $this->contentEnd = $this->word(strtoupper($word), $end, $previous, $lastWord);
        }

        $this->content($i, $i + 1, $char);

        return $i + 1;
    }

    /**
     * Track BEGIN … END bodies of compound statements. Returns where scanning resumes.
     */
    private function word(string $word, int $end, string $previous, string $lastWord): int
    {
        $isFirst = $this->words === [];

        if ($this->bodyOpener !== null) {
            $closes = $word === 'END' && $previous !== '.' && $this->peekWords($end, 1) === [$this->bodyOpener];

            if ($closes && --$this->bodyOpenerDepth === 0) {
                $this->bodyOpener = null;
                $this->bodyStarted = true;
                $this->depth--;
                preg_match('/\G\s*[A-Za-z_]+/', $this->sql, $match, 0, $end);

                return $end + strlen($match[0] ?? '');
            }

            if ($word === $this->bodyOpener && $this->opensControlStatement($word, $end, $previous, $lastWord)) {
                $this->bodyOpenerDepth++;
            }
        } elseif ($this->depth === 0 && ! $this->bodyStarted && $this->hasControlBodies() && $this->isCompound()) {
            if (in_array($word, self::SIMPLE_BODY, true) && ! ($word === 'SET' && $lastWord === 'CHARACTER')) {
                $this->bodyStarted = true;
            } elseif ($word === 'CASE') {
                // Closed by END CASE, as a CASE inside BEGIN … END is.
                $this->bodyStarted = true;
                $this->depth++;

                return $end;
            } elseif (in_array($word, ['IF', 'LOOP', 'WHILE', 'REPEAT'], true)
                && ! ($word === 'IF' && $this->peekWords($end, 2) === ['NOT', 'EXISTS'])) {
                $this->bodyOpener = $word;
                $this->bodyOpenerDepth = 1;
                $this->depth++;

                return $end;
            }
        }

        if (count($this->words) < 16) {
            $this->words[] = $word;
        }

        if ($word === 'BEGIN') {
            if ($isFirst) {
                // MariaDB: BEGIN NOT ATOMIC … END; a plain BEGIN starts a transaction.
                if ($this->dialect->anonymousBlocks && $this->peekWords($end, 2) === ['NOT', 'ATOMIC']) {
                    $this->depth++;
                }
            } elseif ($this->isCompound() && (! $this->dialect->compoundNeedsAtomic || $this->peekWords($end, 1) === ['ATOMIC'])) {
                $this->depth++;
            }
        } elseif ($this->depth > 0 && $word === 'CASE') {
            $this->depth++;
        } elseif ($this->depth > 0 && $word === 'END' && $previous !== '.') {
            $qualifier = $this->peekWords($end, 1)[0] ?? null;

            if ($qualifier !== null && in_array($qualifier, self::END_QUALIFIERS, true)) {
                // END IF / END LOOP… close a block BEGIN did not open; END CASE closes a CASE.
                preg_match('/\G\s*[A-Za-z_]+/', $this->sql, $match, 0, $end);
                $end += strlen($match[0] ?? '');

                if ($qualifier === 'CASE') {
                    $this->depth--;
                }
            } else {
                $this->depth--;
            }
        }

        return $end;
    }

    /**
     * MySQL and MariaDB: the body of a routine or trigger may be one IF, CASE or loop
     * without BEGIN … END.
     */
    private function hasControlBodies(): bool
    {
        return ! $this->dialect->compoundNeedsAtomic && ! $this->dialect->slashTerminatedUnits && in_array('PROCEDURE', $this->dialect->compoundObjects, true);
    }

    /**
     * Oracle: an anonymous block or a CREATE of a PL/SQL unit, whose semicolons are its own.
     */
    private function inPlsqlUnit(): bool
    {
        if (! $this->dialect->slashTerminatedUnits) {
            return false;
        }

        $first = $this->words[0] ?? null;

        return $first === 'BEGIN' || $first === 'DECLARE' || $this->isCompound();
    }

    /**
     * Whether a word inside a control body opens a nested statement of its kind, rather
     * than being a function (IF(…), REPEAT(…)) or a clause (DROP TABLE IF EXISTS).
     */
    private function opensControlStatement(string $word, int $end, string $previous, string $lastWord): bool
    {
        return match ($word) {
            'IF' => $previous === ';' || $previous === ':' || ($previous === 'w' && in_array($lastWord, self::STATEMENT_OPENERS, true)),
            'REPEAT' => preg_match('/\G\s*\(/', $this->sql, offset: $end) !== 1,
            default => true,
        };
    }

    private function isCompound(): bool
    {
        if (($this->words[0] ?? null) !== 'CREATE') {
            return false;
        }

        foreach ($this->words as $word) {
            if (in_array($word, self::OBJECT_KINDS, true)) {
                return in_array($word, $this->dialect->compoundObjects, true);
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function peekWords(int $offset, int $count): array
    {
        if (preg_match('/\G'.str_repeat('\s+([A-Za-z_]+)', $count).'\b/', $this->sql, $match, 0, $offset) !== 1) {
            return [];
        }

        return array_values(array_map(strtoupper(...), array_slice($match, 1)));
    }

    private function content(int $start, int $end, string $last): void
    {
        $this->contentStart ??= $start;
        $this->contentEnd = $end;
        $this->previous = $last;
        $this->lastWord = '';
    }

    private function emit(): void
    {
        if ($this->contentStart !== null) {
            [$startLine, $startColumn] = $this->position($this->contentStart);
            [$endLine, $endColumn] = $this->position($this->contentEnd);

            $this->statements[] = new SqlStatement(
                substr($this->sql, $this->contentStart, $this->contentEnd - $this->contentStart),
                $startLine,
                $startColumn,
                $endLine,
                $endColumn,
            );
        }

        $this->reset();
    }

    /**
     * End a T-SQL batch at a GO line; "GO n" runs it n times, as sqlcmd does.
     */
    private function emitBatch(int $count): void
    {
        $before = count($this->statements);
        $this->emit();

        if (count($this->statements) > $before) {
            $batch = $this->statements[count($this->statements) - 1];

            for ($n = 1; $n < min($count, 1000); $n++) {
                $this->statements[] = $batch;
            }
        }
    }

    /**
     * Whether only spaces or tabs come before $i on its line.
     */
    private function atLineStart(int $i): bool
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            $char = $this->sql[$j];

            if ($char === "\n") {
                return true;
            }

            if ($char !== ' ' && $char !== "\t") {
                return false;
            }
        }

        return true;
    }

    private function reset(): void
    {
        $this->contentStart = null;
        $this->contentEnd = 0;
        $this->words = [];
        $this->depth = 0;
        $this->previous = '';
        $this->lastWord = '';
        $this->bodyOpener = null;
        $this->bodyOpenerDepth = 0;
        $this->bodyStarted = false;
    }

    /**
     * @return array{int, int} 1-based line and UTF-16 column.
     */
    private function position(int $offset): array
    {
        $low = 0;
        $high = count($this->lineStarts) - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);

            if ($this->lineStarts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        $prefix = substr($this->sql, $this->lineStarts[$low], $offset - $this->lineStarts[$low]);
        $astral = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $prefix);

        return [$low + 1, mb_strlen($prefix, 'UTF-8') + (is_int($astral) ? $astral : 0) + 1];
    }

    private function isLineComment(string $sql, int $i): bool
    {
        if ($sql[$i] === '#') {
            return $this->dialect->hashComments;
        }

        if ($sql[$i] !== '-' || ($sql[$i + 1] ?? '') !== '-') {
            return false;
        }

        $after = $sql[$i + 2] ?? '';

        return ! $this->dialect->dashCommentNeedsSpace || $after === '' || ctype_space($after) || ctype_cntrl($after);
    }

    private function isExecutableComment(string $sql, int $i): bool
    {
        if (! $this->dialect->executableComments) {
            return false;
        }

        $marker = substr($sql, $i + 2, 2);

        return $marker !== '' && ($marker[0] === '!' || $marker[0] === '+' || $marker === 'M!');
    }

    private function blockCommentEnd(string $sql, int $i): int
    {
        $length = strlen($sql);
        $level = 0;

        for ($j = $i; $j < $length - 1; $j++) {
            $pair = $sql[$j].$sql[$j + 1];

            if ($pair === '/*' && ($level === 0 || $this->dialect->nestedBlockComments)) {
                $level++;
                $j++;
            } elseif ($pair === '*/') {
                $level--;
                $j++;

                if ($level === 0) {
                    return $j + 1;
                }
            }
        }

        return $length;
    }

    private function quotedEnd(int $i, string $close, bool $escapes): int
    {
        for ($j = $i + 1; $j < $this->length; $j++) {
            $char = $this->sql[$j];

            if ($escapes && $char === '\\') {
                $j++;
            } elseif ($char === $close) {
                if (($this->sql[$j + 1] ?? '') !== $close) {
                    return $j + 1;
                }

                $j++;
            }
        }

        return $this->length;
    }

    /**
     * PostgreSQL E'…' (or e'…') strings honour backslash escapes.
     */
    private function hasEscapePrefix(int $i): bool
    {
        $prefix = $this->sql[$i - 1] ?? '';

        return ($prefix === 'E' || $prefix === 'e') && ! $this->isIdentifierChar($this->sql[$i - 2] ?? ' ');
    }

    private function isIdentifierChar(string $char): bool
    {
        return $char !== '' && (ctype_alnum($char) || $char === '_' || $char === '$' || ord($char) >= 0x80);
    }
}
