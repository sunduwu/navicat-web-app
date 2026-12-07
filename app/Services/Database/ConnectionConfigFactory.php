<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Connection\ConnectionConfig;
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
        );
    }

    /**
     * @param  array{type: string, host?: string|null, port?: int|null, username?: string|null, database?: string|null, file_path?: string|null, ssl_mode?: string|null, connect_timeout?: int|null, query_timeout?: int|null}  $input  Validated input.
     */
    public function fromInput(string $id, array $input, #[SensitiveParameter] ?string $password): ConnectionConfig
    {
        return $this->build(
            id: $id,
            type: DatabaseType::from($input['type']),
            host: $input['host'] ?? null,
            port: $input['port'] ?? null,
            username: $input['username'] ?? null,
            password: $password,
            database: $input['database'] ?? null,
            filePath: $input['file_path'] ?? null,
            sslMode: SslMode::tryFrom((string) ($input['ssl_mode'] ?? '')) ?? SslMode::Prefer,
            connectTimeout: $input['connect_timeout'] ?? 10,
            queryTimeout: $input['query_timeout'] ?? 30,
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
            ssl: new SslConfig($sslMode),
        );
    }
}
