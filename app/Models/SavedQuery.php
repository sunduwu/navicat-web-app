<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A named SQL script saved from the query editor.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $connection_profile_id
 * @property string|null $database
 * @property string $name
 * @property string $sql
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ConnectionProfile|null $connectionProfile
 */
class SavedQuery extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'connection_profile_id',
        'database',
        'name',
        'sql',
    ];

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
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }
}
