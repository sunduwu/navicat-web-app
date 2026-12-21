<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One audited operation. Written only by App\Services\Audit\AuditLogger; never updated.
 *
 * @property int $id
 * @property Carbon $occurred_at
 * @property int|null $user_id
 * @property string $action
 * @property string|null $ip
 * @property int|null $connection_profile_id
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property array<string, scalar|null> $context
 * @property-read User|null $user
 */
class AuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'user_id' => 'integer',
            'connection_profile_id' => 'integer',
            'subject_id' => 'integer',
            'context' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
