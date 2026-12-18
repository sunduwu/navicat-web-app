<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Export\SqlExportOptions;
use App\Services\Export\Writers\SqlWriter;
use Closure;

/**
 * The order of an SQL export: settings, drops, tables, rows, then what depends on them.
 */
final readonly class SqlScript
{
    public function __construct(
        private DatabaseDriverInterface&RowExportInterface $driver,
        private SqlWriter $writer,
        private SqlExportOptions $options = new SqlExportOptions,
    ) {}

    /**
     * @param  list<TableReference>  $tables
     * @param  Closure(TableReference, TableStructure): void  $writeRows  Writes one table's rows, from startTable() to endTable().
     * @return list<string> What the file leaves out, for the user.
     */
    public function tables(array $tables, Closure $writeRows): array
    {
        $content = $this->options->content;
        $this->writeTitle();
        $frame = $this->driver->exportScriptFrame();
        $structures = array_map($this->driver->tableStructure(...), $tables);
        $omitted = $content->hasStructure() ? self::all($structures, 'omitted') : [];

        foreach ($omitted as $line) {
            $this->writer->writeComment($line);
        }

        $this->writer->writeStatements($frame['header']);

        if ($content->hasStructure()) {
            if ($this->options->dropTables) {
                $this->writer->writeStatements([...self::all($structures, 'dropReferences'), ...self::all($structures, 'drop')]);
            }

            $this->writer->writeStatements(self::all($structures, 'create'));
        }

        if ($content->hasData()) {
            foreach ($tables as $index => $table) {
                $this->writer->insertInto($structures[$index]->target, $structures[$index]->overridingSystemValue, $structures[$index]->identityInsert);
                $writeRows($table, $structures[$index]);
            }

            $this->writer->writeStatements(self::all($structures, $content->hasStructure() ? 'counters' : 'dataCounters'));
        }

        if ($content->hasStructure()) {
            $this->writer->writeStatements([...self::all($structures, 'indexes'), ...self::all($structures, 'references')]);
        }

        $this->writer->writeStatements($frame['footer']);

        return $omitted;
    }

    /**
     * @param  Closure(): void  $writeRows
     */
    public function query(string $targetTable, Closure $writeRows): void
    {
        $this->writeTitle();
        $frame = $this->driver->exportScriptFrame(forQuery: true);
        $this->writer->writeStatements($frame['header']);
        $this->writer->insertInto($this->driver->quoteIdentifier($targetTable));
        $writeRows();
        $this->writer->writeStatements($frame['footer']);
    }

    private function writeTitle(): void
    {
        $this->writer->writeComment(sprintf('DB Studio SQL export for %s, %s UTC', $this->driver->type()->label(), gmdate('Y-m-d H:i:s')));
    }

    /**
     * @param  list<TableStructure>  $structures
     * @param  'dropReferences'|'drop'|'create'|'counters'|'dataCounters'|'indexes'|'references'|'omitted'  $list
     * @return list<string>
     */
    private static function all(array $structures, string $list): array
    {
        return array_merge(...array_map(static fn (TableStructure $structure): array => $structure->{$list}, $structures));
    }
}
