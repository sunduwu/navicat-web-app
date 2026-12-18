<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Support\Sql\SqlDialect;
use Closure;

/**
 * INSERT statements of up to 100 rows and 512 KB (a server may refuse 1 MB), and the other statements of an SQL script. The
 * engine's syntax comes in as functions. Where scripts are split on GO lines (SQL Server),
 * every statement is its own batch.
 */
final class SqlWriter extends TextRowWriter
{
    private const ROWS_PER_INSERT = 100;

    private const MAX_STATEMENT_BYTES = 524288;

    private string $target = '';

    private bool $overrideIdentity = false;

    /** @var array{column: string, on: string, off: string}|null */
    private ?array $identityInsert = null;

    /** The statement that ends explicit identity values after this table's rows. */
    private ?string $identityOff = null;

    /** @var list<ExportColumn> */
    private array $columns = [];

    private string $insert = '';

    private int $statementRows = 0;

    private int $statementBytes = 0;

    /**
     * @param  Closure(bool|int|float|string|RawBytes|null, ExportColumn): string  $literal
     * @param  Closure(string): string  $quote  Quotes a column name.
     * @param  bool  $goBatches  End every statement with a GO line.
     */
    public function __construct(private readonly Closure $literal, private readonly Closure $quote, private readonly bool $goBatches = false)
    {
        parent::__construct();
    }

    public static function for(DatabaseDriverInterface&RowExportInterface $driver): self
    {
        return new self($driver->exportLiteral(...), $driver->quoteIdentifier(...), SqlDialect::for($driver->type())->goBatches);
    }

    /**
     * Where the next table's rows go.
     *
     * @param  string  $target  Quoted table name.
     * @param  array{column: string, on: string, off: string}|null  $identityInsert  Statements around
     *                                                                               rows that give the identity column its values (SQL Server).
     */
    public function insertInto(string $target, bool $overrideIdentity = false, ?array $identityInsert = null): void
    {
        $this->target = $target;
        $this->overrideIdentity = $overrideIdentity;
        $this->identityInsert = $identityInsert;
    }

    public function startTable(string $name, array $columns): void
    {
        $this->columns = $columns;
        $names = ValueText::uniqueNames(array_map(static fn (ExportColumn $column): string => $column->name, $columns));
        $this->identityOff = null;

        if ($this->identityInsert !== null && in_array($this->identityInsert['column'], $names, true)) {
            $this->writeStatements([$this->identityInsert['on']]);
            $this->identityOff = $this->identityInsert['off'];
        }

        $this->insert = 'INSERT INTO '.$this->target.' ('.implode(', ', array_map($this->quote, $names)).')'
            .($this->overrideIdentity ? ' OVERRIDING SYSTEM VALUE' : '')." VALUES\n";
    }

    public function row(array $cells): void
    {
        $row = '('.implode(', ', array_map($this->literal, $cells, $this->columns)).')';

        if ($this->statementRows >= self::ROWS_PER_INSERT
            || ($this->statementRows > 0 && $this->statementBytes + strlen($row) + 2 > self::MAX_STATEMENT_BYTES)) {
            $this->endStatement();
        }

        $before = $this->statementRows === 0 ? $this->insert : ",\n";
        $this->output->write($before.$row);
        $this->statementRows++;
        $this->statementBytes += strlen($before) + strlen($row);
    }

    public function endTable(): void
    {
        $this->endStatement();

        if ($this->identityOff !== null) {
            $this->writeStatements([$this->identityOff]);
            $this->identityOff = null;
        }
    }

    /**
     * @param  list<string>  $statements  Without their final semicolon.
     */
    public function writeStatements(array $statements): void
    {
        foreach ($statements as $statement) {
            $lastLine = substr($statement, (int) strrpos("\n".$statement, "\n"));
            // A comment at the end would swallow the semicolon.
            $this->output->write($statement.(str_contains($lastLine, '--') || str_contains($lastLine, '#') ? "\n;\n" : ";\n").($this->goBatches ? "GO\n" : ''));
        }
    }

    public function writeComment(string $text): void
    {
        $this->output->write('-- '.trim((string) preg_replace('/[\p{Z}\p{C}]+/u', ' ', $text))."\n");
    }

    private function endStatement(): void
    {
        if ($this->statementRows > 0) {
            $this->output->write($this->goBatches ? ";\nGO\n" : ";\n");
        }

        $this->statementRows = $this->statementBytes = 0;
    }
}
