<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Enums\ExportStatus;
use App\Models\DataExport;

/**
 * JSON shape of an export. What it was made from (SQL, filter values) is never sent.
 */
final class ExportPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function export(DataExport $export): array
    {
        $expired = $export->status === ExportStatus::Completed && $export->expires_at?->isPast() === true;

        return [
            'id' => $export->id,
            'name' => $export->name,
            'fileName' => $export->fileName(),
            'connectionId' => $export->connection_profile_id,
            'connectionName' => $export->connection_name,
            'format' => $export->format->value,
            'status' => ($expired ? ExportStatus::Expired : $export->status)->value,
            'tablesTotal' => $export->tables_total,
            'tablesDone' => $export->tables_done,
            'rowsWritten' => $export->rows_written,
            'rowsEstimate' => $export->rows_estimate,
            'bytesWritten' => $export->bytes_written,
            'warnings' => $export->warnings ?? [],
            'error' => $export->error_code === null ? null : ['code' => $export->error_code, 'message' => (string) $export->error_message],
            'cancelRequested' => $export->cancel_requested,
            'silentSeconds' => $export->silentSeconds(),
            'createdAt' => $export->created_at->toIso8601String(),
            'finishedAt' => $export->finished_at?->toIso8601String(),
            'expiresAt' => $export->expires_at?->toIso8601String(),
        ];
    }
}
