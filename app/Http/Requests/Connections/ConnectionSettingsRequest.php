<?php

declare(strict_types=1);

namespace App\Http\Requests\Connections;

use App\Drivers\Oracle\OracleConnectDescriptor;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Models\ConnectionProfile;
use App\Services\Database\CertificateInspector;
use App\Services\Database\EngineCatalog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * Validation shared by every request carrying connection settings.
 *
 * These checks are the first layer only: ConnectionPolicy re-validates host, port and
 * file path (DNS resolution, SSRF ranges, allowed directories) when a connection is
 * actually opened, and drivers reject DSN-breaking characters.
 */
abstract class ConnectionSettingsRequest extends FormRequest
{
    /** RFC 1123 host name, IPv4, or bracket-less IPv6. */
    private const HOST_PATTERN = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.?|[0-9A-Fa-f:.]+)$/';

    /** Relative path below the SQLite directory: name segments only, no "..". */
    private const FILE_PATTERN = '/^(?!.*(?:^|\/)\.\.?(?:\/|$))[A-Za-z0-9_\-. ]+(?:\/[A-Za-z0-9_\-. ]+)*$/';

    /** SSH user name: never starts with "-", so it cannot be read as an option by ssh. */
    public const SSH_USER_PATTERN = '/^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$/';

    /** A pinned key's fingerprint as ssh-keygen prints it. */
    public const FINGERPRINT_PATTERN = '/^SHA256:[A-Za-z0-9+\/]{43}$/';

    /** Private keys ssh reads: OpenSSH format, or PEM RSA / EC / PKCS#8. */
    private const PRIVATE_KEY_PATTERN = '/-----BEGIN (?:OPENSSH |RSA |EC )?PRIVATE KEY-----/';

    public const SSH_KEY_MAX_BYTES = 16384;

    /** No control characters, ';' or quotes (DSN / conninfo separators). */
    private const SAFE_NAME_PATTERN = '/^[^\x00-\x1F\x7F;\'"\\\\]+$/u';

    /**
     * @return array<string, list<mixed>>
     */
    protected function settingsRules(): array
    {
        $type = DatabaseType::tryFrom((string) $this->input('type'));
        $fileBased = $type?->isFileBased() ?? false;
        $files = $type?->acceptsTlsFiles() ?? false;
        $timeouts = (array) config('database-connections.timeouts', []);

        return [
            'type' => ['required', 'string', Rule::enum(DatabaseType::class), $this->engineAvailable()],
            'host' => $fileBased ? ['prohibited'] : ['required', 'string', 'max:253', 'regex:'.self::HOST_PATTERN],
            'port' => $fileBased ? ['prohibited'] : ['nullable', 'integer', 'between:1,65535'],
            'username' => $fileBased ? ['prohibited'] : ['required', 'string', 'max:128', 'regex:'.self::SAFE_NAME_PATTERN],
            'password' => $fileBased ? ['prohibited'] : ['nullable', 'string', 'max:1024'],
            'database' => match (true) {
                $fileBased => ['prohibited'],
                // A service name or SID goes into the connect descriptor: a plain name only.
                $type === DatabaseType::Oracle => ['required', 'string', 'max:128', 'regex:'.OracleConnectDescriptor::NAME_PATTERN],
                default => ['nullable', 'string', 'max:128', 'regex:'.self::SAFE_NAME_PATTERN],
            },
            'oracle_connect_by' => $type === DatabaseType::Oracle ? ['nullable', 'string', Rule::in(['service', 'sid'])] : ['prohibited'],
            'file_path' => $fileBased ? ['required', 'string', 'max:255', 'regex:'.self::FILE_PATTERN] : ['prohibited'],
            'ssl_mode' => ['nullable', 'string', Rule::in($this->sslModes($type))],
            // TLS files as PEM text: absent keeps the stored one, null removes it.
            'ssl_ca' => $files ? ['sometimes', 'nullable', 'string', 'max:'.CertificateInspector::MAX_BYTES] : ['prohibited'],
            'ssl_cert' => $files ? ['sometimes', 'nullable', 'string', 'max:'.CertificateInspector::MAX_BYTES] : ['prohibited'],
            'ssl_key' => $files ? ['sometimes', 'nullable', 'string', 'max:'.CertificateInspector::MAX_BYTES] : ['prohibited'],
            // SSH tunnel: absent keeps what is stored. Secrets: absent keeps, null removes.
            'ssh' => $fileBased ? ['prohibited'] : ['sometimes', 'array:enabled,host,port,username,auth,password,private_key,passphrase,trusted_fingerprint'],
            'ssh.enabled' => ['sometimes', 'boolean'],
            'ssh.host' => ['nullable', 'string', 'max:253', 'regex:'.self::HOST_PATTERN, 'required_if_accepted:ssh.enabled'],
            'ssh.port' => ['nullable', 'integer', 'between:1,65535'],
            'ssh.username' => ['nullable', 'string', 'regex:'.self::SSH_USER_PATTERN, 'required_if_accepted:ssh.enabled'],
            'ssh.auth' => ['nullable', 'string', Rule::in(['password', 'key']), 'required_if_accepted:ssh.enabled'],
            'ssh.password' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'ssh.private_key' => ['sometimes', 'nullable', 'string', 'max:'.self::SSH_KEY_MAX_BYTES],
            'ssh.passphrase' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'ssh.trusted_fingerprint' => ['sometimes', 'nullable', 'string', 'regex:'.self::FINGERPRINT_PATTERN],
            'connect_timeout' => ['nullable', 'integer', 'between:1,'.(int) ($timeouts['connect_max'] ?? 60)],
            'query_timeout' => ['nullable', 'integer', 'between:1,'.(int) ($timeouts['query_max'] ?? 600)],
        ];
    }

    /**
     * Validated settings in the shape ConnectionConfigFactory::fromInput() expects.
     *
     * @return array{type: string, host?: string|null, port?: int|null, username?: string|null, database?: string|null, file_path?: string|null, ssl_mode?: string|null, connect_timeout?: int|null, query_timeout?: int|null, options?: array<string, string>|null}
     */
    public function settings(): array
    {
        $type = DatabaseType::from((string) $this->validated('type'));
        $timeouts = (array) config('database-connections.timeouts', []);

        return [
            'type' => $type->value,
            'host' => $this->stringOrNull('host'),
            'port' => $this->filled('port') ? (int) $this->validated('port') : null,
            'username' => $this->stringOrNull('username'),
            'database' => $this->stringOrNull('database'),
            'file_path' => $this->stringOrNull('file_path'),
            'ssl_mode' => $this->stringOrNull('ssl_mode') ?? $type->defaultSslMode()->value,
            'connect_timeout' => $this->filled('connect_timeout') ? (int) $this->validated('connect_timeout') : (int) ($timeouts['connect_default'] ?? 10),
            'query_timeout' => $this->filled('query_timeout') ? (int) $this->validated('query_timeout') : (int) ($timeouts['query_default'] ?? 30),
            'options' => $type === DatabaseType::Oracle ? ['oracle_connect_by' => $this->stringOrNull('oracle_connect_by') ?? 'service'] : null,
        ];
    }

    /**
     * Each uploaded file is read before anything is stored.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateSsh($validator);

            if ($validator->errors()->hasAny(['ssl_ca', 'ssl_cert', 'ssl_key'])) {
                return;
            }

            $inspector = app(CertificateInspector::class);
            $changes = $this->certificateChanges();

            foreach (['ssl_ca', 'ssl_cert'] as $field) {
                if (is_string($changes[$field] ?? null)) {
                    try {
                        $inspector->certificate($changes[$field]);
                    } catch (InvalidArgumentException $exception) {
                        $validator->errors()->add($field, $exception->getMessage());
                    }
                }
            }

            $mode = SslMode::tryFrom((string) $this->input('ssl_mode'));
            $type = DatabaseType::tryFrom((string) $this->input('type'));

            if ($mode !== null && in_array($mode, [SslMode::VerifyCa, SslMode::VerifyFull], true) && ($type?->acceptsTlsFiles() ?? false)
                && ! $validator->errors()->has('ssl_mode')) {
                $ca = array_key_exists('ssl_ca', $changes) ? $changes['ssl_ca'] : $this->existingProfile()?->ssl_ca;

                if ($ca === null) {
                    $validator->errors()->add('ssl_ca', 'Verifying the server needs its CA certificate. Upload it, or choose another mode.');
                }
            }

            if (is_string($changes['ssl_key'] ?? null) && ! $validator->errors()->has('ssl_cert')) {
                try {
                    // Against a certificate sent with it; the stored one is checked when saving.
                    $inspector->assertKey($changes['ssl_key'], is_string($changes['ssl_cert'] ?? null) ? $changes['ssl_cert'] : null);
                } catch (InvalidArgumentException $exception) {
                    $validator->errors()->add('ssl_key', $exception->getMessage());
                }
            }
        });
    }

    /**
     * SSH checks that need more than one field, or what is already stored.
     */
    private function validateSsh(Validator $validator): void
    {
        if (! $this->exists('ssh') || $validator->errors()->has('ssh')) {
            return;
        }

        $changes = $this->sshChanges();
        $existing = $this->existingProfile();
        $enabled = (bool) ($changes['ssh_enabled'] ?? ($existing !== null && $existing->ssh_enabled));

        if (is_string($changes['ssh_private_key'] ?? null) && preg_match(self::PRIVATE_KEY_PATTERN, $changes['ssh_private_key']) !== 1) {
            $validator->errors()->add('ssh.private_key', 'This is not a private key ssh can read (OpenSSH or PEM format).');
        }

        if (! $enabled) {
            return;
        }

        if (! (bool) config('database-connections.ssh.enabled', true)) {
            $validator->errors()->add('ssh.enabled', 'SSH tunnels are turned off on this server.');

            return;
        }

        $type = DatabaseType::tryFrom((string) $this->input('type'));

        if ($type !== null && ! $type->verifiesNameThroughTunnel() && $this->input('ssl_mode') === SslMode::VerifyFull->value) {
            $validator->errors()->add('ssl_mode', DatabaseType::TUNNEL_VERIFY_FULL_MESSAGE);
        }

        $stored = static fn (string $field): bool => $existing?->hasSshSecret($field) ?? false;
        $has = static fn (string $field): bool => array_key_exists($field, $changes) ? $changes[$field] !== null : $stored($field);
        $auth = $changes['ssh_auth'] ?? $existing?->ssh_auth;

        if ($auth === 'password' && ! $has('ssh_password')) {
            $validator->errors()->add('ssh.password', 'Enter the SSH password.');
        } elseif ($auth === 'key' && ! $has('ssh_private_key') && ! $validator->errors()->has('ssh.private_key')) {
            $validator->errors()->add('ssh.private_key', 'Upload the SSH private key.');
        }
    }

    /**
     * The SSH settings this request changes, as model attributes: plain fields as sent,
     * secrets only when sent (a string replaces, null removes). Fields not sent are not
     * in the array.
     *
     * @return array<string, bool|int|string|null>
     */
    public function sshChanges(): array
    {
        if (! is_array($this->input('ssh'))) {
            return [];
        }

        $changes = [];
        $fields = ['enabled' => 'ssh_enabled', 'host' => 'ssh_host', 'port' => 'ssh_port', 'username' => 'ssh_username', 'auth' => 'ssh_auth'];

        foreach ($fields as $key => $column) {
            if ($this->exists('ssh.'.$key)) {
                $value = $this->input('ssh.'.$key);
                $changes[$column] = match ($key) {
                    'enabled' => $this->boolean('ssh.enabled'),
                    'port' => is_numeric($value) ? (int) $value : 22,
                    default => is_string($value) && trim($value) !== '' ? trim($value) : null,
                };
            }
        }

        foreach (['password' => 'ssh_password', 'private_key' => 'ssh_private_key', 'passphrase' => 'ssh_passphrase'] as $key => $column) {
            if ($this->exists('ssh.'.$key)) {
                $value = $this->input('ssh.'.$key);
                $changes[$column] = match (true) {
                    ! is_string($value) || $value === '' => null,
                    // A key file ends with a line break (ssh refuses one without it).
                    $key === 'private_key' => trim($value)."\n",
                    default => $value,
                };
            }
        }

        return $changes;
    }

    /**
     * The host key fingerprint the user confirmed in the dialog, if any.
     */
    public function trustedFingerprint(): ?string
    {
        $value = $this->input('ssh.trusted_fingerprint');

        return is_string($value) && preg_match(self::FINGERPRINT_PATTERN, $value) === 1 ? $value : null;
    }

    /**
     * The saved profile these settings belong to, if any (only the user's own).
     */
    protected function existingProfile(): ?ConnectionProfile
    {
        $profile = $this->route('connection');

        return $profile instanceof ConnectionProfile ? $profile : null;
    }

    /**
     * The TLS files this request changes: a PEM text replaces, null removes; fields not
     * sent are not in the array.
     *
     * @return array<string, string|null>
     */
    public function certificateChanges(): array
    {
        $changes = [];

        foreach (['ssl_ca', 'ssl_cert', 'ssl_key'] as $field) {
            if ($this->exists($field)) {
                $value = $this->input($field);
                // PEM ends with a line break (the request trims strings).
                $changes[$field] = is_string($value) && trim($value) !== '' ? trim($value)."\n" : null;
            }
        }

        return $changes;
    }

    /**
     * The password typed in the form, untrimmed; null when left blank.
     */
    public function password(): ?string
    {
        $password = $this->validated('password');

        return is_string($password) && $password !== '' ? $password : null;
    }

    /**
     * @return list<string>
     */
    private function sslModes(?DatabaseType $type): array
    {
        return array_map(static fn (SslMode $mode): string => $mode->value, $type?->sslModes() ?? [SslMode::Disable]);
    }

    private function engineAvailable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $type = DatabaseType::tryFrom((string) $value);

            if ($type === null) {
                return;
            }

            $engine = app(EngineCatalog::class)->describe($type);

            if (! $engine['driverRegistered']) {
                $fail(sprintf('%s connections are planned for Phase %d and not available yet.', $engine['label'], $engine['plannedPhase']));
            } elseif (! $engine['extensionLoaded']) {
                $fail(sprintf('%s connections are unavailable: the PHP extension "%s" is not loaded on the server.', $engine['label'], $engine['requiredExtension']));
            }
        };
    }

    private function stringOrNull(string $key): ?string
    {
        $value = $this->validated($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
