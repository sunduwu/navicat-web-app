<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Backup\BackupContent;
use App\Enums\Backup\ScheduleFrequency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A backup made daily or weekly (Phase 9B), and how long its backups are kept.
 *
 * @property int $id
 * @property int $connection_profile_id
 * @property string $database
 * @property list<array{schema: string|null, name: string}>|null $tables
 * @property BackupContent $content
 * @property ScheduleFrequency $frequency
 * @property int|null $weekday ISO day, 1 = Monday.
 * @property string $time "HH:MM" in the app timezone.
 * @property int|null $keep_last
 * @property int|null $keep_days
 * @property bool $enabled
 * @property int $created_by
 * @property Carbon|null $last_run_at
 * @property string|null $last_status
 * @property Carbon|null $next_run_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ConnectionProfile $connectionProfile
 * @property-read User $creator
 */
class BackupSchedule extends Model
{
    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tables' => 'array',
            'content' => BackupContent::class,
            'frequency' => ScheduleFrequency::class,
            'weekday' => 'integer',
            'keep_last' => 'integer',
            'keep_days' => 'integer',
            'enabled' => 'boolean',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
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

    /** @return HasMany<DatabaseBackup, $this> */
    public function backups(): HasMany
    {
        return $this->hasMany(DatabaseBackup::class, 'schedule_id');
    }
}
