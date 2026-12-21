<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConnectionAccessLevel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A saved connection shared with one user (Phase 9A). Access is Read or Write, never Owner.
 *
 * @property int $id
 * @property int $connection_profile_id
 * @property int $user_id
 * @property ConnectionAccessLevel $access
 * @property int|null $granted_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read ConnectionProfile $profile
 */
class ConnectionShare extends Model
{
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'connection_profile_id' => 'integer',
            'user_id' => 'integer',
            'granted_by' => 'integer',
            'access' => ConnectionAccessLevel::class,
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
    public function profile(): BelongsTo
    {
        return $this->belongsTo(ConnectionProfile::class, 'connection_profile_id');
    }
}
