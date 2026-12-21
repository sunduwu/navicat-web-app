<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedCredential;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use Database\Factories\ConnectionProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A saved database connection owned by one user.
 *
 * The password is encrypted at rest (EncryptedCredential), hidden from serialization
 * and not mass assignable: it is only set through setPassword() by
 * ConnectionProfileService.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string|null $color
 * @property string|null $folder
 * @property DatabaseType $type
 * @property string|null $host
 * @property int|null $port
 * @property string|null $username
 * @property string|null $password
 * @property string|null $database
 * @property string|null $file_path
 * @property SslMode $ssl_mode
 * @property string|null $ssl_ca PEM, encrypted at rest
 * @property string|null $ssl_cert PEM, encrypted at rest
 * @property string|null $ssl_key PEM, encrypted at rest
 * @property array{ca?: array<string, string>|null, cert?: array<string, string>|null}|null $ssl_meta
 * @property array<string, string>|null $options Engine parameters (Oracle: oracle_connect_by).
 * @property bool $ssh_enabled
 * @property string|null $ssh_host
 * @property int $ssh_port
 * @property string|null $ssh_username
 * @property string|null $ssh_auth "password" or "key"
 * @property string|null $ssh_password encrypted at rest
 * @property string|null $ssh_private_key encrypted at rest
 * @property string|null $ssh_passphrase encrypted at rest
 * @property string|null $ssh_host_key pinned public key line ("ssh-ed25519 AAAA…")
 * @property string|null $ssh_host_key_fingerprint SHA256:… of the pinned key
 * @property int $connect_timeout
 * @property int $query_timeout
 * @property string|null $last_error_code
 * @property string|null $last_error
 * @property string|null $server_version
 * @property Carbon|null $last_connected_at
 * @property Carbon|null $last_tested_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 */
class ConnectionProfile extends Model
{
    /** @use HasFactory<ConnectionProfileFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'color',
        'folder',
        'type',
        'host',
        'port',
        'username',
        'database',
        'file_path',
        'ssl_mode',
        'connect_timeout',
        'query_timeout',
        'options',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'ssl_ca',
        'ssl_cert',
        'ssl_key',
        'ssh_password',
        'ssh_private_key',
        'ssh_passphrase',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'ssl_mode' => 'prefer',
        'ssh_enabled' => false,
        'ssh_port' => 22,
        'connect_timeout' => 10,
        'query_timeout' => 30,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DatabaseType::class,
            'ssl_mode' => SslMode::class,
            'port' => 'integer',
            'password' => EncryptedCredential::class,
            'ssl_ca' => EncryptedCredential::class,
            'ssl_cert' => EncryptedCredential::class,
            'ssl_key' => EncryptedCredential::class,
            'ssl_meta' => 'array',
            'options' => 'array',
            'ssh_enabled' => 'boolean',
            'ssh_port' => 'integer',
            'ssh_password' => EncryptedCredential::class,
            'ssh_private_key' => EncryptedCredential::class,
            'ssh_passphrase' => EncryptedCredential::class,
            'connect_timeout' => 'integer',
            'query_timeout' => 'integer',
            'last_connected_at' => 'datetime',
            'last_tested_at' => 'datetime',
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
     * @return HasMany<ConnectionShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(ConnectionShare::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function hasPassword(): bool
    {
        $raw = $this->getAttributes()['password'] ?? null;

        return is_string($raw) && $raw !== '';
    }

    public function hasSslKey(): bool
    {
        $raw = $this->getAttributes()['ssl_key'] ?? null;

        return is_string($raw) && $raw !== '';
    }

    /**
     * Whether an encrypted SSH secret is stored, without decrypting it.
     */
    public function hasSshSecret(string $field): bool
    {
        $raw = $this->getAttributes()[$field] ?? null;

        return is_string($raw) && $raw !== '';
    }

    public function setPassword(#[\SensitiveParameter] ?string $password): void
    {
        $this->password = $password === '' ? null : $password;
    }

    /**
     * Identifier used for live connections and events; never the name (may change).
     */
    public function connectionKey(): string
    {
        return 'profile:'.$this->id;
    }
}
