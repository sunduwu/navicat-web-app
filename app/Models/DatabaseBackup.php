<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\DatabaseType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One backup file kept on the server (Phase 9B), and its progress.
 *
 * @property string $id
 * @property int|null $connection_profile_id
 * @property string $connection_name
 * @property int $created_by
 * @property int|null $schedule_id
 * @property DatabaseType $engine
 * @property string|null $server_version
 * @property string $database
 * @property list<array{schema: string|null, name: string}>|null $tables Null: the whole database.
 * @property list<array{schema: string|null, name: string}>|null $covered_tables Whole-database data-only backups: the tables they hold.
 * @property BackupContent $content
 * @property BackupKind $kind
 * @property BackupStatus $status
 * @property string|null $phase
 * @property string|null $current_object
 * @property int $bytes
 * @property string|null $checksum
 * @property string|null $file_path
 * @property string|null $tool
 * @property string|null $tool_version
 * @property string|null $error_code
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $cancel_requested_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ConnectionProfile|null $connectionProfile
 * @property-read User $creator
 * @property-read BackupSchedule|null $schedule
 */
class DatabaseBackup extends Model
{
    use HasUuids;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['file_path', 'checksum'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'engine' => DatabaseType::class,
            'tables' => 'array',
            'covered_tables' => 'array',
            'content' => BackupContent::class,
            'kind' => BackupKind::class,
            'status' => BackupStatus::class,
            'bytes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'expires_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ConnectionProfile, $this> */
    public function connectionProfile(): BelongsTo
    {
        return $this->belongsTo(ConnectionProfile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<BackupSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(BackupSchedule::class, 'schedule_id');
    }

    public function isWholeDatabase(): bool
    {
        return $this->tables === null || $this->tables === [];
    }
}
