<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Data\Database\Connection\SslConfig;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Exceptions\Database\ConnectionNotAllowedException;
use App\Models\ConnectionProfile;
use SensitiveParameter;

/**
 * Builds the decrypted ConnectionConfig handed to DatabaseConnectionManager, from a
 * saved profile or from validated (unsaved) form input.
 *
 * SQLite profiles store a path relative to the first allowed directory; it is resolved
 * here so users never type or see server paths. ConnectionPolicy still validates the
 * result (symlinks, "..", application database).
 */
final class ConnectionConfigFactory
{
    /**
     * @param  list<string>  $sqliteDirectories
     */
    public function __construct(private readonly array $sqliteDirectories) {}

    public function fromProfile(ConnectionProfile $profile): ConnectionConfig
    {
        return $this->build(
            id: $profile->connectionKey(),
            type: $profile->type,
            host: $profile->host,
            port: $profile->port,
            username: $profile->username,
            password: $profile->password,
            database: $profile->database,
            filePath: $profile->file_path,
            sslMode: $profile->ssl_mode,
            connectTimeout: $profile->connect_timeout,
            queryTimeout: $profile->query_timeout,
            certificates: ['ssl_ca' => $profile->ssl_ca, 'ssl_cert' => $profile->ssl_cert, 'ssl_key' => $profile->ssl_key],
            ssh: $this->sshFromAttributes(self::sshAttributes($profile)),
            options: self::options($profile->type, $profile->options),
        );
    }

    /**
     * The SSH settings of a profile with $changes applied, as ConnectionProfileService
     * stores them: a changed host or port drops the pinned host key.
     *
     * @param  array<string, bool|int|string|null>  $changes  ConnectionSettingsRequest::sshChanges()
     * @return array<string, bool|int|string|null>
     */
    public static function mergeSsh(?ConnectionProfile $existing, #[SensitiveParameter] array $changes): array
    {
        $attributes = $existing === null ? ['ssh_enabled' => false, 'ssh_port' => 22] : self::sshAttributes($existing);
        $merged = $changes + $attributes;

        if (($merged['ssh_host'] ?? null) !== ($attributes['ssh_host'] ?? null) || ($merged['ssh_port'] ?? 22) !== ($attributes['ssh_port'] ?? 22)) {
            $merged['ssh_host_key'] = null;
            $merged['ssh_host_key_fingerprint'] = null;
        }

        return $merged;
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private static function sshAttributes(ConnectionProfile $profile): array
    {
        return [
            'ssh_enabled' => $profile->ssh_enabled,
            'ssh_host' => $profile->ssh_host,
            'ssh_port' => $profile->ssh_port,
            'ssh_username' => $profile->ssh_username,
            'ssh_auth' => $profile->ssh_auth,
            'ssh_password' => $profile->ssh_password,
            'ssh_private_key' => $profile->ssh_private_key,
            'ssh_passphrase' => $profile->ssh_passphrase,
            'ssh_host_key' => $profile->ssh_host_key,
            'ssh_host_key_fingerprint' => $profile->ssh_host_key_fingerprint,
        ];
    }

    /**
     * Only the secret of the chosen authentication is passed on.
     *
     * @param  array<string, bool|int|string|null>  $attributes
     */
    private function sshFromAttributes(#[SensitiveParameter] array $attributes): ?SshTunnelConfig
    {
        if (($attributes['ssh_enabled'] ?? false) !== true || ! is_string($attributes['ssh_host'] ?? null) || ! is_string($attributes['ssh_username'] ?? null)) {
            return null;
        }

        $key = ($attributes['ssh_auth'] ?? null) === 'key';
        $text = static fn (string $field): ?string => is_string($attributes[$field] ?? null) ? $attributes[$field] : null;

        return new SshTunnelConfig(
            host: $attributes['ssh_host'],
            port: (int) ($attributes['ssh_port'] ?? 22),
            username: $attributes['ssh_username'],
            password: $key ? null : $text('ssh_password'),
            privateKey: $key ? $text('ssh_private_key') : null,
            passphrase: $key ? $text('ssh_passphrase') : null,
            hostKey: $text('ssh_host_key'),
        );
    }

    /**
     * @param  array{type: string, host?: string|null, port?: int|null, username?: string|null, database?: string|null, file_path?: string|null, ssl_mode?: string|null, connect_timeout?: int|null, query_timeout?: int|null, options?: array<string, string>|null}  $input  Validated input.
     * @param  array<string, string|null>  $certificates  Changed TLS files (ssl_ca, ssl_cert, ssl_key): a value replaces, null removes, an absent key keeps what $existing has.
     * @param  array<string, bool|int|string|null>  $ssh  Changed SSH settings (ConnectionSettingsRequest::sshChanges()); absent ones come from $existing.
     */
    public function fromInput(string $id, array $input, #[SensitiveParameter] ?string $password, #[SensitiveParameter] array $certificates = [], ?ConnectionProfile $existing = null, #[SensitiveParameter] array $ssh = []): ConnectionConfig
    {
        foreach (['ssl_ca', 'ssl_cert', 'ssl_key'] as $field) {
            if (! array_key_exists($field, $certificates)) {
                $certificates[$field] = $existing?->{$field};
            }
        }

        return $this->build(
            id: $id,
            type: DatabaseType::from($input['type']),
            host: $input['host'] ?? null,
            port: $input['port'] ?? null,
            username: $input['username'] ?? null,
            password: $password,
            database: $input['database'] ?? null,
            filePath: $input['file_path'] ?? null,
            sslMode: SslMode::tryFrom((string) ($input['ssl_mode'] ?? '')) ?? DatabaseType::from($input['type'])->defaultSslMode(),
            connectTimeout: $input['connect_timeout'] ?? 10,
            queryTimeout: $input['query_timeout'] ?? 30,
            certificates: $certificates,
            ssh: $this->sshFromAttributes(self::mergeSsh($existing, $ssh)),
            options: self::options(DatabaseType::from($input['type']), $input['options'] ?? null),
        );
    }

    /**
     * Absolute path of a SQLite file given relative to the first allowed directory.
     *
     * @throws ConnectionNotAllowedException
     */
    public function sqlitePath(string $relative): string
    {
        $directory = $this->sqliteDirectories[0] ?? null;

        if ($directory === null) {
            throw new ConnectionNotAllowedException('SQLite connections are disabled: no directory is configured.');
        }

        return rtrim($directory, '\\/').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * @param  array<string, string|null>  $certificates  ssl_ca, ssl_cert, ssl_key PEM text.
     * @param  array<string, string>  $options  Engine parameters (Oracle: oracle_connect_by).
     */
    private function build(
        string $id,
        DatabaseType $type,
        ?string $host,
        ?int $port,
        ?string $username,
        #[SensitiveParameter] ?string $password,
        ?string $database,
        ?string $filePath,
        SslMode $sslMode,
        int $connectTimeout,
        int $queryTimeout,
        #[SensitiveParameter] array $certificates = [],
        ?SshTunnelConfig $ssh = null,
        array $options = [],
    ): ConnectionConfig {
        if ($type->isFileBased()) {
            return new ConnectionConfig(
                id: $id,
                type: $type,
                filePath: $filePath === null || $filePath === '' ? null : $this->sqlitePath($filePath),
                connectTimeoutSeconds: $connectTimeout,
                queryTimeoutSeconds: $queryTimeout,
            );
        }

        return new ConnectionConfig(
            id: $id,
            type: $type,
            host: $host,
            port: $port,
            username: $username,
            password: $password,
            database: $database === '' ? null : $database,
            connectTimeoutSeconds: $connectTimeout,
            queryTimeoutSeconds: $queryTimeout,
            ssl: new SslConfig($sslMode, $certificates['ssl_ca'] ?? null, $certificates['ssl_cert'] ?? null, $certificates['ssl_key'] ?? null),
            ssh: $ssh,
            options: $options,
        );
    }

    /**
     * The engine parameters a driver may read; anything else stored is dropped.
     *
     * @param  array<mixed>|null  $stored
     * @return array<string, string>
     */
    private static function options(DatabaseType $type, ?array $stored): array
    {
        if ($type !== DatabaseType::Oracle) {
            return [];
        }

        return ['oracle_connect_by' => ($stored['oracle_connect_by'] ?? null) === 'sid' ? 'sid' : 'service'];
    }
}
