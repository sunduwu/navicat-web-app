<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\TableDataRequest;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Export\ExportFailedException;

/**
 * Optional driver ability (DriverFeature::DataExport): every row of a table or a
 * statement, whole and uncapped, read one by one.
 *
 * Everything between beginExport() and endExport() belongs to one read-only transaction.
 * One stream at a time: read it to its end, or call endExport(), before anything else
 * runs on the connection.
 */
interface RowExportInterface
{
    /**
     * Open one read-only snapshot. The engine refuses every write until endExport().
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function beginExport(int $timeoutSeconds): void;

    /**
     * Close the stream and the snapshot, and restore the session. Never throws: a session
     * that cannot be restored is disconnected.
     */
    public function endExport(): void;

    /**
     * What the export's reads cannot promise, in words for the user (SQL Server without
     * snapshot isolation reads rows as they are committed). Set by beginExport().
     *
     * @return list<string>
     */
    public function exportWarnings(): array;

    /**
     * The table's rows with the request's columns, filter, search and sort. Its page and
     * row limits are ignored.
     *
     * @param  list<array<string, scalar>>  $keys  Only the rows with these keys, which all
     *                                             have the same columns; [] for all that match.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function streamTable(TableReference $table, TableDataRequest $request, array $keys = []): ExportRowStream;

    /**
     * The rows of one statement written by the user.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     * @throws ExportFailedException no_rows_returned, several_results (while reading)
     */
    public function streamQuery(string $sql): ExportRowStream;

    /**
     * A value as an SQL literal of this engine, for a file that starts with
     * exportScriptFrame()'s header.
     */
    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string;

    /**
     * The statements that create a table again, from the engine's own catalogue.
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function tableStructure(TableReference $table): TableStructure;

    /**
     * The statements an SQL file starts and ends with. Also prepares this session so that
     * values and structure come out the way that header expects: call it after
     * beginExport() and before anything is read.
     *
     * @param  bool  $forQuery  The rows come from a statement of the user, which must mean what
     *                          it means outside an export: the session is left as it is.
     * @return array{header: list<string>, footer: list<string>}
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function exportScriptFrame(bool $forQuery = false): array;
}
