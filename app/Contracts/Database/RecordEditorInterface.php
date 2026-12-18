<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Records\BoundStatement;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\RowChange;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;

/**
 * Optional driver ability (DriverFeature::RecordEditing): the SQL for editing table
 * rows in the data viewer, and an explicit transaction around a set of edits.
 *
 * Statements are generated here, in the engine's syntax; the caller has already
 * checked every column name against the table and runs them with executeQuery().
 */
interface RecordEditorInterface
{
    /**
     * INSERT, UPDATE or DELETE for one change, with the values as bindings.
     */
    public function rowChangeStatement(TableReference $table, RowChange $change): BoundStatement;

    /**
     * The same statement with the values written as SQL literals, for display only
     * (the SQL preview before changes are applied). Never executed.
     *
     * @throws NotConnectedException
     */
    public function rowChangePreview(TableReference $table, RowChange $change): string;

    /**
     * Why the data viewer may not write a column of this type in this engine (e.g. a SQL
     * Server identity or rowversion), or null when it may. Generated and binary columns
     * are read-only on every engine already.
     */
    public function columnReadOnlyReason(string $dataType, bool $autoIncrement): ?string;

    /**
     * Why the server would store this text differently from what was written (a
     * character outside the column's code page, a time the type rounds), or null.
     * Values the server refuses with an error are left to it.
     *
     * @throws NotConnectedException
     */
    public function valueProblem(DataColumn $column, string $value): ?string;

    /**
     * How many rows have exactly this key (used to tell an update that changed nothing
     * from one whose row is gone).
     *
     * @param  array<string, scalar|null>  $key
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function countRowsWithKey(TableReference $table, array $key, QueryOptions $options): int;

    /**
     * Start a transaction on this connection. Statements run with executeQuery() then
     * belong to it until commitTransaction() or rollBackTransaction().
     *
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function beginTransaction(): void;

    /**
     * @throws QueryExecutionException
     * @throws NotConnectedException
     */
    public function commitTransaction(): void;
}
