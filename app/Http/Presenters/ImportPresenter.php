<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\DataImport;

final class ImportPresenter
{
    /**
     * The import without the file's values: fit for lists.
     *
     * @return array<string, mixed>
     */
    public function import(DataImport $import): array
    {
        return [
            'id' => $import->id,
            'name' => $import->name,
            'connectionId' => $import->connection_profile_id,
            'connectionName' => $import->connection_name,
            'format' => $import->format->value,
            'positionName' => $import->format->positionName(),
            'status' => $import->status->value,
            'target' => $import->target,
            'fileBytes' => $import->file_bytes,
            'receivedBytes' => $import->received_bytes,
            'bytesRead' => $import->bytes_read,
            'rows' => [
                'read' => $import->rows_read,
                'inserted' => $import->rows_inserted,
                'updated' => $import->rows_updated,
                'kept' => $import->rows_kept,
                'bad' => $import->rows_bad,
            ],
            'statementsRun' => $import->statements_run,
            'warnings' => $import->warnings ?? [],
            'error' => $import->error_code === null ? null : ['code' => $import->error_code, 'message' => (string) $import->error_message],
            'hasRejectedRows' => $import->rejected_path !== null && $import->expires_at?->isFuture() === true,
            'cancelRequested' => $import->cancel_requested,
            'silentSeconds' => $import->silentSeconds(),
            'createdAt' => $import->created_at->toIso8601String(),
            'finishedAt' => $import->finished_at?->toIso8601String(),
            'expiresAt' => $import->expires_at?->toIso8601String(),
        ];
    }

    /**
     * With what was read from the file, for its owner.
     *
     * @return array<string, mixed>
     */
    public function detail(DataImport $import): array
    {
        return $this->import($import) + [
            'inspection' => $import->inspection,
            'badRows' => $import->bad_rows ?? [],
        ];
    }
}
