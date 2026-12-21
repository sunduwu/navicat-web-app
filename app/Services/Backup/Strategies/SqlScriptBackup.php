<?php

declare(strict_types=1);

namespace App\Services\Backup\Strategies;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Export\SqlExportOptions;
use App\Enums\Backup\BackupContent;
use App\Enums\SqlExportContent;
use App\Exceptions\Backup\BackupFailedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Export\SqlScript;
use App\Services\Export\Writers\SqlWriter;
use App\Support\Database\ErrorMessageSanitizer;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlFileReader;
use App\Support\Sql\SqlSecretRedactor;

/**
 * Built-in backups as a gzip-compressed SQL script (CockroachDB, and SQLite backups of
 * chosen tables or of the structure alone): the Phase 7A SQL export writes it from one
 * read-only snapshot, and a restore runs it statement by statement with the Phase 7B
 * SQL file reader.
 */
final readonly class SqlScriptBackup
{
    public function __construct(private ErrorMessageSanitizer $sanitizer) {}

    /**
     * @param  list<TableReference>  $tables
     * @param  list<string>  $before  Statements written before the script (whole-database structure).
     * @param  list<string>  $after  Statements written after it (views, triggers, constraints).
     */
    public function write(
        DatabaseDriverInterface&RowExportInterface $driver,
        array $tables,
        BackupContent $content,
        string $partPath,
        BackupProgress $progress,
        int $timeoutSeconds,
        array $before = [],
        array $after = [],
        ?SqlExportContent $tablesContent = null,
    ): void {
        $writer = SqlWriter::for($driver);
        $tablesContent ??= match ($content) {
            BackupContent::Both => SqlExportContent::StructureAndData,
            BackupContent::Structure => SqlExportContent::Structure,
            BackupContent::Data => SqlExportContent::Data,
        };
        // Structure starts with DROP TABLE IF EXISTS, so it also loads over the original.
        $script = new SqlScript($driver, $writer, new SqlExportOptions($tablesContent, dropTables: $tablesContent->hasStructure()));

        $driver->beginExport($timeoutSeconds);
        try {
            $writer->open('compress.zlib://'.$partPath);
            $writer->writeStatements($before);
            $script->tables($tables, function (TableReference $table, $structure) use ($driver, $writer, $progress): void {
                $progress->object($table->name);
                $stream = $driver->streamTable($table, new TableDataRequest(columns: $structure->insertColumns));
                $writer->startTable($table->name, $stream->columns);
                foreach ($stream->rows as $row) {
                    $writer->row($row);
                    $progress->bytes($writer->bytesWritten());
                    $progress->check();
                }
                $writer->endTable();
            });
            $writer->writeStatements($after);
            $writer->close();
            $progress->bytes((int) @filesize($partPath));
        } catch (\Throwable $exception) {
            $writer->abort();

            throw $exception;
        } finally {
            $driver->endExport();
        }
    }

    /**
     * Runs a script backup on the driver's connection, stopping at the first error.
     */
    public function run(DatabaseDriverInterface $driver, string $filePath, BackupProgress $progress, ?ConnectionConfig $config, int $timeoutSeconds): void
    {
        $reader = new SqlFileReader('compress.zlib://'.$filePath, SqlDialect::for($driver->type()));
        $number = 0;

        try {
            foreach ($reader->statements() as $statement) {
                $number++;
                $progress->check();

                try {
                    $driver->executeQuery($statement->sql, [], new QueryOptions(maxRows: 1, timeoutSeconds: $timeoutSeconds));
                } catch (DatabaseDriverException $exception) {
                    throw new BackupFailedException('restore_failed', sprintf(
                        'Statement %d on line %d failed: %s',
                        $number,
                        $statement->startLine,
                        $this->sanitizer->sanitize(SqlSecretRedactor::redact($exception->getMessage()), $config),
                    ));
                }

                $progress->bytes($reader->bytesRead());
            }
        } catch (ImportFailedException) {
            throw new BackupFailedException('backup_damaged', 'This backup file is damaged or missing.');
        }
    }
}
