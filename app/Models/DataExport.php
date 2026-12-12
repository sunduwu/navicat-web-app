<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;
use App\Enums\ExportStatus;
use App\Services\Export\FileNames;
use Database\Factories\DataExportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One background export and its progress.
 *
 * @property string $id
 * @property int $user_id
 * @property int|null $connection_profile_id
 * @property string $connection_name
 * @property string $name
 * @property ExportFormat $format
 * @property ExportSourceKind $source_kind
 * @property array<string, mixed>|null $source
 * @property array<string, mixed>|null $options
 * @property ExportStatus $status
 * @property bool $cancel_requested
 * @property string|null $session_id
 * @property int $tables_total
 * @property int $tables_done
 * @property int $rows_written
 * @property int|null $rows_estimate
 * @property int $bytes_written
 * @property list<string>|null $warnings
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $file_path
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read ConnectionProfile|null $connectionProfile
 */
class DataExport extends Model
{
    /** @use HasFactory<DataExportFactory> */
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
        'source_kind',
        'source',
        'options',
        'status',
        'tables_total',
        'rows_estimate',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'source',
        'options',
        'session_id',
        'file_path',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => ExportFormat::class,
            'source_kind' => ExportSourceKind::class,
            'source' => 'encrypted:array',
            'options' => 'encrypted:array',
            'status' => ExportStatus::class,
            'cancel_requested' => 'boolean',
            'tables_total' => 'integer',
            'tables_done' => 'integer',
            'rows_written' => 'integer',
            'rows_estimate' => 'integer',
            'bytes_written' => 'integer',
            'warnings' => 'array',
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
     * @param  Builder<DataExport>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', [ExportStatus::Queued->value, ExportStatus::Running->value]);
    }

    /** Whether the download is a ZIP with one file per table. */
    public function isZip(): bool
    {
        return $this->tables_total > 1 && $this->format !== ExportFormat::Sql;
    }

    public function extension(): string
    {
        return $this->isZip() ? 'zip' : $this->format->extension();
    }

    public function mime(): string
    {
        return $this->isZip() ? 'application/zip' : $this->format->mime();
    }

    public function fileName(): string
    {
        return FileNames::safe($this->name).'.'.$this->extension();
    }

    /** Seconds since its worker last reported; null unless it is running. */
    public function silentSeconds(): ?int
    {
        return $this->status === ExportStatus::Running && $this->heartbeat_at !== null
            ? max(0, (int) $this->heartbeat_at->diffInSeconds(now()))
            : null;
    }

    /**
     * End the export, unless it has ended already (or left the status it was expected to
     * have). What it was made from is no longer needed and may be sensitive.
     *
     * @param  list<string>  $warnings
     */
    public function finish(ExportStatus $status, ?string $errorCode = null, ?string $message = null, array $warnings = [], ?Carbon $expiresAt = null, ?ExportStatus $from = null): bool
    {
        $ended = self::query()->whereKey($this->id)
            ->when($from === null, static fn (Builder $query) => $query->pending(), static fn (Builder $query) => $query->where('status', $from))
            ->update([
                'status' => $status->value,
                'error_code' => $errorCode,
                'error_message' => $message,
                'warnings' => $warnings === [] ? null : json_encode($warnings, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'finished_at' => now(),
                'expires_at' => $expiresAt,
                'source' => null,
                'options' => null,
                'session_id' => null,
            ]) > 0;

        $this->refresh();

        return $ended;
    }
}
