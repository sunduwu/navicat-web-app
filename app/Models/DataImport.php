<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use Database\Factories\DataImportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * One import: its uploaded file, what was found in it, its progress and its report.
 *
 * @property string $id
 * @property int $user_id
 * @property int|null $connection_profile_id
 * @property string $connection_name
 * @property string $name
 * @property ImportFormat $format
 * @property array{database: string|null, schema: string|null, table: string|null} $target
 * @property array<string, mixed>|null $options
 * @property array<string, mixed>|null $inspection
 * @property ImportStatus $status
 * @property bool $cancel_requested
 * @property string|null $session_id
 * @property string|null $file_path
 * @property int $file_bytes
 * @property int $received_bytes
 * @property int $bytes_read
 * @property int $rows_read
 * @property int $rows_inserted
 * @property int $rows_updated
 * @property int $rows_kept
 * @property int $rows_bad
 * @property int $statements_run
 * @property list<array{position: int, column: string|null, reason: string}>|null $bad_rows
 * @property list<string>|null $warnings
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $rejected_path
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read ConnectionProfile|null $connectionProfile
 */
class DataImport extends Model
{
    /** @use HasFactory<DataImportFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'connection_profile_id',
        'connection_name',
        'name',
        'format',
        'target',
        'status',
        'file_bytes',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'options',
        'inspection',
        'session_id',
        'file_path',
        'rejected_path',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => ImportFormat::class,
            'target' => 'encrypted:array',
            'options' => 'encrypted:array',
            'inspection' => 'encrypted:array',
            'status' => ImportStatus::class,
            'cancel_requested' => 'boolean',
            'file_bytes' => 'integer',
            'received_bytes' => 'integer',
            'bytes_read' => 'integer',
            'rows_read' => 'integer',
            'rows_inserted' => 'integer',
            'rows_updated' => 'integer',
            'rows_kept' => 'integer',
            'rows_bad' => 'integer',
            'statements_run' => 'integer',
            'bad_rows' => 'encrypted:array',
            'warnings' => 'array',
            'error_message' => 'encrypted',
            'heartbeat_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<ConnectionProfile, $this>
     */
    public function connectionProfile(): BelongsTo
    {
        return $this->belongsTo(ConnectionProfile::class);
    }

    /**
     * @param  Builder<DataImport>  $query
     */
    public function scopeUnfinished(Builder $query): void
    {
        $query->whereIn('status', array_filter(ImportStatus::cases(), static fn (ImportStatus $status): bool => ! $status->isFinished()));
    }

    /** Seconds since its worker last reported; null unless a worker has it. */
    public function silentSeconds(): ?int
    {
        return $this->status->isWorking() && $this->heartbeat_at !== null
            ? max(0, (int) $this->heartbeat_at->diffInSeconds(now()))
            : null;
    }

    /**
     * End the import, unless it has ended already (or left the status it was expected to
     * have). Its options and samples are no longer needed and may be sensitive.
     */
    public function finish(ImportStatus $status, ?string $errorCode = null, ?string $message = null, ?ImportStatus $from = null): bool
    {
        $ended = self::query()->whereKey($this->id)
            ->when($from === null, static fn (Builder $query) => $query->unfinished(), static fn (Builder $query) => $query->where('status', $from))
            ->update([
                'status' => $status->value,
                'error_code' => $errorCode,
                // A query update skips the casts.
                'error_message' => $message === null ? null : Crypt::encryptString($message),
                'finished_at' => now(),
                'options' => null,
                'inspection' => null,
                'session_id' => null,
            ]) > 0;

        $this->refresh();

        return $ended;
    }
}
