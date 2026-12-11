<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Editor\ScriptRun;
use App\Models\ConnectionProfile;
use App\Models\QueryHistoryEntry;
use App\Models\User;
use App\Support\Sql\SqlSecretRedactor;

/**
 * Records editor runs per user and keeps only the newest EditorLimits::$historyLimit.
 */
final class QueryHistoryService
{
    private const ERROR_MESSAGE_CHARS = 1000;

    public function __construct(private readonly EditorLimits $limits) {}

    public function record(User $user, ConnectionProfile $profile, string $sql, ScriptRun $run): QueryHistoryEntry
    {
        // Account passwords typed into the editor are not kept in the application database.
        $sql = SqlSecretRedactor::redact($sql);
        $truncated = strlen($sql) > $this->limits->historySqlBytes;
        $error = $run->firstError();

        $entry = new QueryHistoryEntry([
            'connection_profile_id' => $profile->id,
            'connection_name' => $profile->name,
            'database' => $run->database,
            'sql' => $truncated ? mb_strcut($sql, 0, $this->limits->historySqlBytes, 'UTF-8') : $sql,
            'sql_truncated' => $truncated,
            'statement_count' => $run->statementCount,
            'failed_count' => $run->failedCount(),
            'status' => $run->status(),
            'error_message' => $error?->errorMessage === null ? null : mb_substr(SqlSecretRedactor::redact($error->errorMessage), 0, self::ERROR_MESSAGE_CHARS),
            'duration_ms' => (int) round($run->totalTimeMs),
            'affected_rows' => $run->affectedRows(),
        ]);
        $entry->user_id = $user->id;
        $entry->save();

        $this->prune($user);

        return $entry;
    }

    private function prune(User $user): void
    {
        $oldestKept = QueryHistoryEntry::query()->ownedBy($user)
            ->orderByDesc('id')
            ->skip($this->limits->historyLimit - 1)
            ->value('id');

        if (is_int($oldestKept)) {
            QueryHistoryEntry::query()->ownedBy($user)->where('id', '<', $oldestKept)->delete();
        }
    }
}
