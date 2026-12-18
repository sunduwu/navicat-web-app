<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Editor\ScriptRun;
use App\Data\Database\Editor\StatementOutcome;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Models\QueryHistoryEntry;
use App\Models\SavedQuery;

/**
 * JSON shapes of the SQL editor API.
 */
final class QueryPresenter
{
    /** Characters of each statement echoed back (the editor has the full text). */
    private const STATEMENT_PREVIEW_CHARS = 2000;

    private const HISTORY_PREVIEW_CHARS = 300;

    /**
     * @return array<string, mixed>
     */
    public function run(ScriptRun $run): array
    {
        return [
            'runId' => $run->runId,
            'database' => $run->database,
            'readOnly' => $run->readOnly,
            'cancelled' => $run->cancelled,
            'transactionRolledBack' => $run->transactionRolledBack,
            'statementCount' => $run->statementCount,
            'notRun' => $run->notRunCount(),
            'totalTimeMs' => round($run->totalTimeMs, 2),
            'statements' => array_map($this->outcome(...), $run->outcomes),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function historyEntry(QueryHistoryEntry $entry, bool $withSql = false): array
    {
        $data = [
            'id' => $entry->id,
            'connectionId' => $entry->connection_profile_id,
            'connectionName' => $entry->connection_name,
            'database' => $entry->database,
            'preview' => mb_substr(preg_replace('/\s+/u', ' ', trim($entry->sql)) ?? '', 0, self::HISTORY_PREVIEW_CHARS),
            'statementCount' => $entry->statement_count,
            'failedCount' => $entry->failed_count,
            'status' => $entry->status,
            'errorMessage' => $entry->error_message,
            'durationMs' => $entry->duration_ms,
            'affectedRows' => $entry->affected_rows,
            'sqlTruncated' => $entry->sql_truncated,
            'createdAt' => $entry->created_at->toIso8601String(),
        ];

        return $withSql ? $data + ['sql' => $entry->sql] : $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function savedQuery(SavedQuery $query, bool $withSql = true): array
    {
        $data = [
            'id' => $query->id,
            'name' => $query->name,
            'connectionId' => $query->connection_profile_id,
            'database' => $query->database,
            'updatedAt' => $query->updated_at->toIso8601String(),
        ];

        return $withSql ? $data + ['sql' => $query->sql] : $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function outcome(StatementOutcome $outcome): array
    {
        $result = $outcome->result;

        return [
            'index' => $outcome->index,
            'sql' => mb_substr($outcome->statement->sql, 0, self::STATEMENT_PREVIEW_CHARS),
            'range' => $outcome->statement->range(),
            'status' => $outcome->status,
            'timeMs' => round($outcome->executionTimeMs, 2),
            'hasResultSet' => $result?->hasResultSet() ?? false,
            'columns' => $result === null ? [] : $this->columns($result),
            'rows' => $result->rows ?? [],
            'rowCount' => $result?->rowCount() ?? 0,
            'truncated' => $result->truncated ?? false,
            'rowsOmitted' => $outcome->rowsOmitted,
            'affectedRows' => $result?->affectedRows,
            'messages' => $result->messages ?? [],
            // Further result sets of the same statement (a SQL Server batch), in order.
            'moreResults' => array_map(fn (int $position, QueryResult $part): array => [
                'columns' => $this->columns($part),
                'rows' => $part->rows,
                'rowCount' => $part->rowCount(),
                'truncated' => $part->truncated,
                'rowsOmitted' => in_array($position, $outcome->omittedParts, true),
            ], array_keys($result->moreResults ?? []), $result->moreResults ?? []),
            'error' => $outcome->failed() ? [
                'code' => $outcome->errorCode,
                'message' => $outcome->errorMessage,
                'sqlState' => $outcome->sqlState,
                'engineCode' => $outcome->engineCode,
            ] : null,
        ];
    }

    /**
     * @return list<array{name: string, type: string|null}>
     */
    private function columns(QueryResult $result): array
    {
        return array_map(static fn (ResultColumn $column): array => [
            'name' => $column->name,
            'type' => $column->nativeType,
        ], $result->columns);
    }
}
