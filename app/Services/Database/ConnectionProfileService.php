<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Connection\ConnectionState;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Enums\DatabaseType;
use App\Exceptions\Database\DatabaseDriverException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Export\ExportService;
use App\Services\Import\ImportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Use cases for saved connection profiles: CRUD, test, connect, disconnect, reconnect.
 *
 * Authorization (ownership + permission) is enforced by ConnectionProfilePolicy in the
 * controllers before these methods run. Every connection attempt goes through
 * DatabaseConnectionManager, which applies the network policy, timeouts and error
 * sanitization; nothing here talks to a database server directly.
 */
final class ConnectionProfileService
{
    /** Attributes that change how the server is reached; editing them disconnects. */
    private const CONNECTION_FIELDS = ['type', 'host', 'port', 'username', 'database', 'file_path', 'ssl_mode', 'connect_timeout', 'query_timeout'];

    /** Attributes that say which server is read, and as whom. */
    private const TARGET_FIELDS = ['type', 'host', 'port', 'username', 'file_path'];

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseConnectionRegistry $registry,
        private readonly ConnectionConfigFactory $configs,
        private readonly AuditLogger $audit,
        private readonly MetadataCache $metadataCache,
        private readonly ExportService $exports,
        private readonly ImportService $imports,
        private readonly CertificateInspector $certificates,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Validated profile attributes (no password).
     * @param  array<string, string|null>  $certificates  TLS files to store (ConnectionSettingsRequest::certificateChanges()).
     */
    public function create(User $owner, array $attributes, #[SensitiveParameter] ?string $password, #[SensitiveParameter] array $certificates = []): ConnectionProfile
    {
        $profile = new ConnectionProfile;
        $profile->fill($this->normalize($attributes));
        $profile->user_id = $owner->id;
        $profile->setPassword($password);
        $this->applyCertificates($profile, $certificates);
        $profile->save();

        $this->audit->record('connection.created', $owner, $this->auditContext($profile));

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $attributes  Validated attributes; absent keys are kept.
     * @param  bool  $replacePassword  False keeps the saved password (the form left it blank).
     * @param  array<string, string|null>  $certificates  TLS files to change; absent ones are kept.
     */
    public function update(User $actor, ConnectionProfile $profile, array $attributes, bool $replacePassword, #[SensitiveParameter] ?string $password, #[SensitiveParameter] array $certificates = []): ConnectionProfile
    {
        $profile->fill($this->normalize($attributes + ['type' => $profile->type->value]));

        if ($replacePassword) {
            $profile->setPassword($password);
        }

        $changedCertificates = $this->applyCertificates($profile, $certificates);
        $reconnectNeeded = $profile->isDirty([...self::CONNECTION_FIELDS, 'password']) || $changedCertificates !== [];

        if ($profile->isDirty(self::TARGET_FIELDS)) {
            $this->exports->cancelForConnection($actor, $profile);
            $this->imports->cancelForConnection($actor, $profile);
        }

        $profile->save();

        if ($reconnectNeeded) {
            // Settings changed: close anything opened with the old settings.
            $this->connections->disconnect($profile->connectionKey());
            $this->registry->markDisconnected($actor->id, $profile->id);
        }

        $this->audit->record('connection.updated', $actor, $this->auditContext($profile) + [
            'password_changed' => $replacePassword,
            'certificates_changed' => implode(',', $changedCertificates),
        ]);

        return $profile;
    }

    public function duplicate(User $actor, ConnectionProfile $source): ConnectionProfile
    {
        $copy = $source->replicate(['last_error_code', 'last_error', 'server_version', 'last_connected_at', 'last_tested_at']);
        $copy->name = $this->uniqueCopyName($source);
        $copy->user_id = $actor->id;
        $copy->save();

        $this->audit->record('connection.duplicated', $actor, $this->auditContext($copy) + ['source_id' => $source->id]);

        return $copy;
    }

    public function delete(User $actor, ConnectionProfile $profile): void
    {
        $this->exports->cancelForConnection($actor, $profile);
        $this->imports->cancelForConnection($actor, $profile);
        $this->connections->disconnect($profile->connectionKey());
        $this->registry->markDisconnected($actor->id, $profile->id);

        $this->metadataCache->forget($actor->id, $profile->id);

        $context = $this->auditContext($profile);
        $profile->delete();

        $this->audit->record('connection.deleted', $actor, $context);
    }

    /**
     * Test a saved profile on a throw-away connection.
     */
    public function test(User $actor, ConnectionProfile $profile): ConnectionTestResult
    {
        $result = $this->connections->test($this->configs->fromProfile($profile));

        $profile->forceFill([
            'last_tested_at' => now(),
            'last_error_code' => $result->success ? null : $result->errorCode,
            'last_error' => $result->success ? null : Str::limit($result->message, 490),
            'server_version' => $result->success ? $result->serverVersion : $profile->server_version,
        ])->save();

        $this->audit->record('connection.tested', $actor, $this->auditContext($profile) + [
            'success' => $result->success,
            'error_code' => $result->errorCode,
        ]);

        return $result;
    }

    /**
     * Test unsaved settings from the connection dialog. When editing an existing profile
     * with a blank password field, the saved password is used.
     *
     * @param  array{type: string, host?: string|null, port?: int|null, username?: string|null, database?: string|null, file_path?: string|null, ssl_mode?: string|null, connect_timeout?: int|null, query_timeout?: int|null}  $settings
     * @param  array<string, string|null>  $certificates  TLS files typed in the dialog; absent ones come from $existing.
     */
    public function testSettings(User $actor, array $settings, #[SensitiveParameter] ?string $password, ?ConnectionProfile $existing = null, #[SensitiveParameter] array $certificates = []): ConnectionTestResult
    {
        if ($password === null && $existing !== null) {
            $password = $existing->password;
        }

        $result = $this->connections->test($this->configs->fromInput('adhoc:'.Str::uuid()->toString(), $settings, $password, $certificates, $existing));

        $this->audit->record('connection.tested_settings', $actor, [
            'connection_id' => $existing?->id,
            'type' => $settings['type'],
            'host' => $settings['host'] ?? null,
            'port' => $settings['port'] ?? null,
            'success' => $result->success,
            'error_code' => $result->errorCode,
        ]);

        return $result;
    }

    /**
     * Open a verified connection and mark the profile connected for this user.
     *
     * @throws DatabaseDriverException With a sanitized, user-safe message.
     */
    public function connect(User $actor, ConnectionProfile $profile): ConnectionState
    {
        try {
            $driver = $this->connections->connection($this->configs->fromProfile($profile));
            $result = $driver->testConnection();
        } catch (DatabaseDriverException $exception) {
            $this->registry->markDisconnected($actor->id, $profile->id);
            $profile->forceFill([
                'last_error_code' => $exception->errorCode(),
                'last_error' => Str::limit($exception->getMessage(), 490),
            ])->save();
            $this->audit->record('connection.connect_failed', $actor, $this->auditContext($profile) + ['error_code' => $exception->errorCode()]);

            throw $exception;
        }

        $profile->forceFill([
            'last_connected_at' => now(),
            'last_error_code' => null,
            'last_error' => null,
            'server_version' => $result->serverVersion,
        ])->save();

        // A fresh connection starts with fresh metadata (the schema may have changed).
        $this->metadataCache->flush($actor->id, $profile->id);
        $this->audit->record('connection.connected', $actor, $this->auditContext($profile));

        return $this->registry->markConnected($actor->id, $profile, $result->serverVersion, $result->encrypted);
    }

    public function disconnect(User $actor, ConnectionProfile $profile): ConnectionState
    {
        $this->connections->disconnect($profile->connectionKey());
        $this->registry->markDisconnected($actor->id, $profile->id);
        $this->audit->record('connection.disconnected', $actor, $this->auditContext($profile));

        return ConnectionState::disconnected();
    }

    /**
     * @throws DatabaseDriverException
     */
    public function reconnect(User $actor, ConnectionProfile $profile): ConnectionState
    {
        $this->disconnect($actor, $profile);

        return $this->connect($actor, $profile);
    }

    public function state(User $user, ConnectionProfile $profile): ConnectionState
    {
        return $this->registry->state($user->id, $profile);
    }

    /**
     * Engine-specific fields that do not apply to the selected engine are cleared, so a
     * profile switched from MySQL to SQLite does not keep a stale host.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalize(array $attributes): array
    {
        $type = DatabaseType::tryFrom((string) ($attributes['type'] ?? ''));

        if ($type?->isFileBased()) {
            return array_merge($attributes, ['host' => null, 'port' => null, 'username' => null, 'database' => null, 'ssl_mode' => 'disable']);
        }

        if ($type !== null) {
            $attributes['file_path'] = null;
        }

        return $attributes;
    }

    private function uniqueCopyName(ConnectionProfile $source): string
    {
        $base = Str::limit($source->name, 88, '').' (copy';

        for ($n = 1; $n < 100; $n++) {
            $candidate = $base.($n === 1 ? ')' : ' '.$n.')');

            if (! DB::table('connection_profiles')->where('user_id', $source->user_id)->where('name', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $base.' '.Str::lower(Str::random(6)).')';
    }

    /**
     * Store the changed TLS files and what may be shown about them.
     *
     * @param  array<string, string|null>  $changes
     * @return list<string> The fields that changed.
     *
     * @throws ValidationException When a key does not belong to the client certificate.
     */
    private function applyCertificates(ConnectionProfile $profile, #[SensitiveParameter] array $changes): array
    {
        $changed = [];

        foreach (['ssl_ca', 'ssl_cert', 'ssl_key'] as $field) {
            if (array_key_exists($field, $changes) && $changes[$field] !== $profile->{$field}) {
                $profile->{$field} = $changes[$field];
                $changed[] = $field;
            }
        }

        if ($changed === []) {
            return [];
        }

        if ($profile->ssl_key !== null && $profile->ssl_cert !== null) {
            try {
                $this->certificates->assertKey($profile->ssl_key, $profile->ssl_cert);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['ssl_key' => $exception->getMessage()]);
            }
        }

        $profile->ssl_meta = [
            'ca' => $profile->ssl_ca === null ? null : $this->certificates->certificate($profile->ssl_ca)->toArray(),
            'cert' => $profile->ssl_cert === null ? null : $this->certificates->certificate($profile->ssl_cert)->toArray(),
        ];

        return $changed;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function auditContext(ConnectionProfile $profile): array
    {
        return [
            'connection_id' => $profile->id,
            'type' => $profile->type->value,
            'host' => $profile->host,
            'port' => $profile->port,
            'database' => $profile->database,
        ];
    }
}
