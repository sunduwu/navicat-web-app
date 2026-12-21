<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionState;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Enums\DatabaseType;
use App\Exceptions\Database\DatabaseDriverException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\Ssh\SshHostKeyTrust;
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
    private const CONNECTION_FIELDS = ['type', 'host', 'port', 'username', 'database', 'file_path', 'ssl_mode', 'connect_timeout', 'query_timeout', 'options'];

    /** Attributes that say which server is read, and as whom. */
    private const TARGET_FIELDS = ['type', 'host', 'port', 'username', 'file_path'];

    /** Where a saved database password is sent (Phase 9A: changing one needs the password again). */
    private const PASSWORD_TARGET = ['type', 'host', 'port', 'username'];

    /** Where saved SSH secrets are sent. */
    private const SSH_TARGET = ['ssh_host', 'ssh_port', 'ssh_username'];

    public const PASSWORD_AGAIN = 'Type the password again: the server or user name changed.';

    public const SSH_SECRET_AGAIN = 'Type the SSH password or key again: the SSH server or user name changed.';

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseConnectionRegistry $registry,
        private readonly ConnectionConfigFactory $configs,
        private readonly AuditLogger $audit,
        private readonly MetadataCache $metadataCache,
        private readonly ExportService $exports,
        private readonly ImportService $imports,
        private readonly CertificateInspector $certificates,
        private readonly SshHostKeyTrust $hostKeys,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Validated profile attributes (no password).
     * @param  array<string, string|null>  $certificates  TLS files to store (ConnectionSettingsRequest::certificateChanges()).
     * @param  array<string, bool|int|string|null>  $ssh  SSH settings (ConnectionSettingsRequest::sshChanges()).
     */
    public function create(User $owner, array $attributes, #[SensitiveParameter] ?string $password, #[SensitiveParameter] array $certificates = [], #[SensitiveParameter] array $ssh = [], ?string $trustedFingerprint = null): ConnectionProfile
    {
        $profile = new ConnectionProfile;
        $profile->fill($this->normalize($attributes));
        $profile->user_id = $owner->id;
        $profile->setPassword($password);
        $this->applyCertificates($profile, $certificates);
        $this->applySsh($profile, $ssh);
        $trusted = $this->trustHostKey($profile, $trustedFingerprint);
        $profile->save();

        $this->audit->record('connection.created', $owner, $this->auditContext($profile));
        $this->auditTrust($owner, $profile, $trusted);

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $attributes  Validated attributes; absent keys are kept.
     * @param  bool  $replacePassword  False keeps the saved password (the form left it blank).
     * @param  array<string, string|null>  $certificates  TLS files to change; absent ones are kept.
     * @param  array<string, bool|int|string|null>  $ssh  SSH settings to change; absent ones are kept.
     */
    public function update(User $actor, ConnectionProfile $profile, array $attributes, bool $replacePassword, #[SensitiveParameter] ?string $password, #[SensitiveParameter] array $certificates = [], #[SensitiveParameter] array $ssh = [], ?string $trustedFingerprint = null): ConnectionProfile
    {
        $profile->fill($this->normalize($attributes + ['type' => $profile->type->value]));

        if ($replacePassword) {
            $profile->setPassword($password);
        }

        $changedCertificates = $this->applyCertificates($profile, $certificates);
        $changedSsh = $this->applySsh($profile, $ssh);
        $this->assertSecretsFollowTarget($profile, $replacePassword, $ssh);
        $trusted = $this->trustHostKey($profile, $trustedFingerprint);
        $changedSsh = $trusted === null ? $changedSsh : array_values(array_unique([...$changedSsh, 'ssh_host_key']));
        $reconnectNeeded = $profile->isDirty([...self::CONNECTION_FIELDS, 'password']) || $changedCertificates !== [] || $changedSsh !== [];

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
            'ssh_changed' => implode(',', $changedSsh),
        ]);
        $this->auditTrust($actor, $profile, $trusted);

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

    /**
     * Forget the pinned SSH host key: nothing connects until a key is trusted again.
     */
    public function forgetHostKey(User $actor, ConnectionProfile $profile): ConnectionProfile
    {
        $fingerprint = $profile->ssh_host_key_fingerprint;
        $profile->forceFill(['ssh_host_key' => null, 'ssh_host_key_fingerprint' => null])->save();
        $this->connections->disconnect($profile->connectionKey());
        $this->registry->markDisconnected($actor->id, $profile->id);

        $this->audit->record('connection.ssh_host_key_forgotten', $actor, $this->auditContext($profile) + ['fingerprint' => $fingerprint]);

        return $profile;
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
        $config = $this->configs->fromProfile($profile);
        $result = $this->unverifiedHostKey($config) ?? $this->connections->test($config);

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
     * @param  array{type: string, host?: string|null, port?: int|null, username?: string|null, database?: string|null, file_path?: string|null, ssl_mode?: string|null, connect_timeout?: int|null, query_timeout?: int|null, options?: array<string, string>|null}  $settings
     * @param  array<string, string|null>  $certificates  TLS files typed in the dialog; absent ones come from $existing.
     * @param  array<string, bool|int|string|null>  $ssh  SSH settings typed in the dialog; absent ones come from $existing.
     */
    public function testSettings(User $actor, array $settings, #[SensitiveParameter] ?string $password, ?ConnectionProfile $existing = null, #[SensitiveParameter] array $certificates = [], #[SensitiveParameter] array $ssh = [], ?string $trustedFingerprint = null): ConnectionTestResult
    {
        if ($existing !== null) {
            $this->assertTestKeepsTarget($existing, $settings, $password !== null, $ssh);
        }

        if ($password === null && $existing !== null) {
            $password = $existing->password;
        }

        $config = $this->configs->fromInput('adhoc:'.Str::uuid()->toString(), $settings, $password, $certificates, $existing, $ssh);

        if ($config->ssh !== null && $config->ssh->hostKey === null && $trustedFingerprint !== null) {
            // Confirmed in the dialog: used for this test only (stored when saving).
            try {
                $config = $config->withSsh($config->ssh->withHostKey($this->hostKeys->confirm($config, $trustedFingerprint)->keyLine));
            } catch (DatabaseDriverException $exception) {
                $config = null;
                $result = ConnectionTestResult::failed($exception->getMessage(), $exception->errorCode());
            }
        }

        $result = $config === null ? $result : ($this->unverifiedHostKey($config) ?? $this->connections->test($config));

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
            return array_merge($attributes, ['host' => null, 'port' => null, 'username' => null, 'database' => null, 'ssl_mode' => 'disable', 'options' => null]);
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
     * The test result that shows an SSH server's key not trusted yet; null when there is
     * no tunnel or its key is pinned. A server that cannot be scanned is a failed test.
     */
    private function unverifiedHostKey(ConnectionConfig $config): ?ConnectionTestResult
    {
        if ($config->ssh === null || $config->ssh->hostKey !== null) {
            return null;
        }

        try {
            return ConnectionTestResult::hostKeyUnverified($this->hostKeys->scan($config), $config->ssh->host);
        } catch (DatabaseDriverException $exception) {
            return ConnectionTestResult::failed($exception->getMessage(), $exception->errorCode());
        }
    }

    /**
     * Pin the key the user confirmed, after a fresh scan by the server still shows it.
     *
     * @throws ValidationException When the server now shows another key, or cannot be scanned.
     */
    private function trustHostKey(ConnectionProfile $profile, ?string $fingerprint): ?string
    {
        if ($fingerprint === null || ! $profile->ssh_enabled || $profile->ssh_host_key !== null) {
            return null;
        }

        try {
            $key = $this->hostKeys->confirm($this->configs->fromProfile($profile), $fingerprint);
        } catch (DatabaseDriverException $exception) {
            throw ValidationException::withMessages(['ssh.trusted_fingerprint' => $exception->getMessage()]);
        }

        $profile->ssh_host_key = $key->keyLine;
        $profile->ssh_host_key_fingerprint = $key->fingerprint;

        return $key->fingerprint;
    }

    private function auditTrust(User $actor, ConnectionProfile $profile, ?string $fingerprint): void
    {
        if ($fingerprint !== null) {
            $this->audit->record('connection.ssh_host_key_trusted', $actor, $this->auditContext($profile) + ['fingerprint' => $fingerprint]);
        }
    }

    /**
     * Store the changed SSH settings. A changed host or port drops the pinned key.
     *
     * @param  array<string, bool|int|string|null>  $changes
     * @return list<string> The fields that changed (names only: values are never logged).
     */
    private function applySsh(ConnectionProfile $profile, #[SensitiveParameter] array $changes): array
    {
        if ($profile->type->isFileBased()) {
            $changes = ['ssh_enabled' => false];
        }

        $changed = [];
        $existing = $profile->exists ? $profile : null;

        foreach (ConnectionConfigFactory::mergeSsh($existing, $changes) as $field => $value) {
            if ($profile->{$field} !== $value) {
                $profile->{$field} = $value;
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * A saved secret goes only where it was typed for. When the server, engine or user name
     * changes, the password must be typed again (and the SSH secret when the SSH server or
     * user changes); otherwise whoever edits a connection (a new owner after a transfer)
     * could point it at their own server and receive the saved password.
     *
     * @param  array<string, bool|int|string|null>  $ssh
     *
     * @throws ValidationException
     */
    private function assertSecretsFollowTarget(ConnectionProfile $profile, bool $passwordGiven, #[SensitiveParameter] array $ssh): void
    {
        $hadPassword = is_string($profile->getRawOriginal('password')) && $profile->getRawOriginal('password') !== '';
        // The SSH server decides where host:port leads, so a new or removed tunnel, or a
        // different SSH server or user, is a new target for the database password too.
        $tunnelMoved = $profile->isDirty('ssh_enabled')
            || (($profile->ssh_enabled || (bool) $profile->getRawOriginal('ssh_enabled')) && $profile->isDirty(self::SSH_TARGET));
        $errors = [];
        if ($hadPassword && ! $passwordGiven && ($profile->isDirty(self::PASSWORD_TARGET) || $tunnelMoved)) {
            $errors['password'] = self::PASSWORD_AGAIN;
        }

        $hadSshSecret = $this->rawFilled($profile->getRawOriginal('ssh_password')) || $this->rawFilled($profile->getRawOriginal('ssh_private_key'));
        $sshSecretGiven = ($ssh['ssh_password'] ?? null) !== null || ($ssh['ssh_private_key'] ?? null) !== null;
        if ($profile->ssh_enabled && $hadSshSecret && ! $sshSecretGiven && $profile->isDirty(self::SSH_TARGET)) {
            $errors['ssh.password'] = self::SSH_SECRET_AGAIN;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The same rule for "Test" with changed settings of a saved connection.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, bool|int|string|null>  $ssh
     *
     * @throws ValidationException
     */
    private function assertTestKeepsTarget(ConnectionProfile $existing, array $settings, bool $passwordGiven, #[SensitiveParameter] array $ssh): void
    {
        $changed = static fn (mixed $new, mixed $old): bool => (string) ($new ?? '') !== (string) ($old ?? '');

        $target = $changed($settings['type'] ?? null, $existing->type->value)
            || $changed($settings['host'] ?? null, $existing->host)
            || $changed($settings['port'] ?? null, $existing->port)
            || $changed($settings['username'] ?? null, $existing->username)
            || $this->tunnelMovedForTest($existing, $ssh);
        $errors = [];
        if (! $passwordGiven && $existing->hasPassword() && $target) {
            $errors['password'] = self::PASSWORD_AGAIN;
        }

        $sshTarget = false;
        foreach (self::SSH_TARGET as $field) {
            $sshTarget = $sshTarget || (array_key_exists($field, $ssh) && $changed($ssh[$field], $existing->{$field}));
        }
        $sshSecretGiven = ($ssh['ssh_password'] ?? null) !== null || ($ssh['ssh_private_key'] ?? null) !== null;
        $hadSshSecret = $existing->hasSshSecret('ssh_password') || $existing->hasSshSecret('ssh_private_key');
        if ($sshTarget && $hadSshSecret && ! $sshSecretGiven) {
            $errors['ssh.password'] = self::SSH_SECRET_AGAIN;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Whether the tested settings use another tunnel than the saved connection (turned on or
     * off, or a different SSH server, port or user while a tunnel is on).
     *
     * @param  array<string, bool|int|string|null>  $ssh
     */
    private function tunnelMovedForTest(ConnectionProfile $existing, #[SensitiveParameter] array $ssh): bool
    {
        $enabled = array_key_exists('ssh_enabled', $ssh) ? (bool) $ssh['ssh_enabled'] : $existing->ssh_enabled;
        if ($enabled !== $existing->ssh_enabled) {
            return true;
        }
        if (! $enabled) {
            return false;
        }
        foreach (self::SSH_TARGET as $field) {
            if (array_key_exists($field, $ssh) && (string) ($ssh[$field] ?? '') !== (string) ($existing->{$field} ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function rawFilled(mixed $raw): bool
    {
        return is_string($raw) && $raw !== '';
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
