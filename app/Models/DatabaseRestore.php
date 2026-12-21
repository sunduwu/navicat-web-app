<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Backup\RestoreMode;
use App\Enums\Backup\RestoreStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One restore of a backup (Phase 9B), and its progress.
 *
 * @property string $id
 * @property string $backup_id
 * @property int|null $target_connection_id
 * @property string $target_connection_name
 * @property string $target_database
 * @property RestoreMode $mode
 * @property bool $keep_owners
 * @property string|null $safety_backup_id
 * @property RestoreStatus $status
 * @property string|null $phase
 * @property string|null $current_object
 * @property int $bytes
 * @property list<string>|null $warnings
 * @property string|null $error_code
 * @property string|null $error
 * @property int $created_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $cancel_requested_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read DatabaseBackup $backup
 * @property-read DatabaseBackup|null $safetyBackup
 * @property-read ConnectionProfile|null $targetConnection
 * @property-read User $creator
 */
class DatabaseRestore extends Model
{
    use HasUuids;

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => RestoreMode::class,
            'keep_owners' => 'boolean',
            'status' => RestoreStatus::class,
            'bytes' => 'integer',
            'warnings' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DatabaseBackup, $this> */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(DatabaseBackup::class, 'backup_id');
    }

    /** @return BelongsTo<DatabaseBackup, $this> */
    public function safetyBackup(): BelongsTo
    {
        return $this->belongsTo(DatabaseBackup::class, 'safety_backup_id');
    }

    /** @return BelongsTo<ConnectionProfile, $this> */
    public function targetConnection(): BelongsTo
    {
        return $this->belongsTo(ConnectionProfile::class, 'target_connection_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
