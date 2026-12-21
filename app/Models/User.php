<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use App\Services\Access\RolePermissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property bool $must_change_password
 * @property Carbon|null $password_reset_at
 * @property Carbon|null $email_verified_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Role and activation are intentionally NOT mass assignable: they must be set
     * explicitly by privileged code paths (console command, App\Services\Access\UserAdministration).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'read_only',
        'is_active' => true,
        'must_change_password' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password_reset_at' => 'datetime',
        ];
    }

    public function hasPermission(Permission $permission): bool
    {
        return $this->is_active
            && ($this->isSuperAdministrator() || app(RolePermissions::class)->allows($this->role, $permission));
    }

    public function isSuperAdministrator(): bool
    {
        return $this->role === Role::SuperAdministrator;
    }
}
