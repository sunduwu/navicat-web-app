<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Query\SortClause;
use App\Data\Database\Records\ChangeSetResult;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\TablePage;

/**
 * JSON shapes of the table data API.
 */
final class TableDataPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function page(TablePage $page): array
    {
        $shape = $page->shape;

        return [
            'table' => [
                'database' => $shape->table->database,
                'schema' => $shape->table->schema,
                'name' => $shape->table->name,
                'kind' => $shape->kind,
            ],
            'columns' => array_map(static fn (DataColumn $column): array => [
                'name' => $column->name,
                'dataType' => $column->dataType,
                'nullable' => $column->nullable,
                'default' => $column->default,
                'autoIncrement' => $column->autoIncrement,
                'primaryKey' => $column->primaryKey,
                'generated' => $column->generated,
                'binary' => $column->binary,
                // Engine-specific reason it cannot be edited (e.g. "identity"), or null.
                'readOnly' => $column->readOnly,
                // Hidden by the engine (CockroachDB's rowid): the grid starts with it hidden.
                'hidden' => $column->hidden,
            ], $shape->columns),
            // Cells are JSON-safe values (BinaryValue serializes to a typed object).
            'rows' => $page->result->rows,
            'page' => $page->page,
            'perPage' => $page->perPage,
            'hasMore' => $page->hasMore(),
            'rowEstimate' => $shape->rowEstimate,
            'orderBy' => array_map(static fn (SortClause $sort): array => [
                'column' => $sort->column,
                'direction' => $sort->direction->value,
            ], $page->orderBy),
            'key' => $shape->key,
            'editing' => [
                'insert' => $shape->editing->insert,
                'update' => $shape->editing->update,
                'delete' => $shape->editing->delete,
                'reason' => $shape->editing->reason,
            ],
            'timeMs' => round($page->result->executionTimeMs, 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function changes(ChangeSetResult $result): array
    {
        if ($result->dryRun) {
            return ['preview' => $result->preview];
        }

        return [
            'inserted' => $result->inserted,
            'updated' => $result->updated,
            'deleted' => $result->deleted,
            'timeMs' => round($result->timeMs, 2),
        ];
    }

    /**
     * @return array{code: string|null, message: string|null, index: int|null, sqlState: string|null}
     */
    public function failure(ChangeSetResult $result): array
    {
        return [
            'code' => $result->errorCode,
            'message' => $result->errorMessage,
            'index' => $result->failedIndex,
            'sqlState' => $result->sqlState,
        ];
    }
}
