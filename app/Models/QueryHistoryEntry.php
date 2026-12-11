<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One run of the query editor.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $connection_profile_id
 * @property string $connection_name
 * @property string|null $database
 * @property string $sql
 * @property bool $sql_truncated
 * @property int $statement_count
 * @property int $failed_count
 * @property string $status
 * @property string|null $error_message
 * @property int $duration_ms
 * @property int|null $affected_rows
 * @property Carbon $created_at
 */
class QueryHistoryEntry extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'query_history';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'connection_profile_id',
        'connection_name',
        'database',
        'sql',
        'sql_truncated',
        'statement_count',
        'failed_count',
        'status',
        'error_message',
        'duration_ms',
        'affected_rows',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sql_truncated' => 'boolean',
            'statement_count' => 'integer',
            'failed_count' => 'integer',
            'duration_ms' => 'integer',
            'affected_rows' => 'integer',
            'created_at' => 'datetime',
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
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }
}
