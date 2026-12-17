<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\TableReference;
use App\Data\Import\DetectedField;
use App\Data\Import\MissingValue;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\RowRejectedException;

/**
 * Optional driver ability (DriverFeature::DataImport): rows written into one table, in one
 * transaction, a batch at a time.
 *
 * beginImport() opens the transaction. Each insertRows() call is all of its rows or none:
 * after a RowRejectedException the import goes on. Any other exception means the import
 * cannot go on. endImport() always ends it: what was not committed is undone.
 */
interface RowImportInterface
{
    /**
     * The table as an import sees it, or null when it does not exist.
     *
     * @throws DatabaseDriverException
     */
    public function importTable(TableReference $table): ?ImportTable;

    /**
     * A column type for a field of a file, for a new table. Needs no connection.
     */
    public function importColumnType(DetectedField $field): string;

    /**
     * Prepare the session and open the transaction.
     *
     * @throws DatabaseDriverException
     */
    public function beginImport(ImportWrite $write): void;

    /**
     * Write rows, with a value for each column of the write in its order.
     *
     * @param  list<list<string|int|bool|RawBytes|MissingValue|null>>  $rows  At most maxBatchRows().
     *
     * @throws RowRejectedException The rows' values: none of the rows was written.
     * @throws DatabaseDriverException
     */
    public function insertRows(array $rows): ImportBatchResult;

    /**
     * The most rows one insertRows() call takes, for the import that is open.
     */
    public function maxBatchRows(): int;

    /**
     * @throws DatabaseDriverException Nothing was kept.
     */
    public function commitImport(): void;

    /**
     * @throws DatabaseDriverException
     */
    public function rollBackImport(): void;

    /**
     * Undo what was not committed and restore the session. Never throws: a session that
     * cannot be restored is disconnected.
     */
    public function endImport(): void;
}
