<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Data\Database\Connection\ConnectionTestResult;
use App\Enums\ConnectionAccessLevel;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\Permission;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use App\Services\Database\DatabaseConnectionRegistry;

/**
 * The ONLY shape in which saved connections leave the server (API and Inertia props).
 *
 * Built from an explicit allow-list of fields: the password, its ciphertext and any
 * server path never appear; "hasPassword" tells the UI whether one is saved.
 */
final class ConnectionProfilePresenter
{
    public function __construct(
        private readonly DatabaseConnectionRegistry $registry,
        private readonly ConnectionAccess $access,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(User $user, ConnectionProfile $profile): array
    {
        $level = $this->access->level($user, $profile);
        $shared = $level !== null && $level !== ConnectionAccessLevel::Owner;

        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'color' => $profile->color,
            // The owner's folders are theirs: a shared connection is grouped apart by the UI.
            'folder' => $shared ? null : $profile->folder,
            // Phase 9A: how this user reaches the connection and what they may do on it.
            'access' => $level?->value,
            'ownerName' => $shared ? $profile->user->name : null,
            'permissions' => array_map(static fn (Permission $p): string => $p->value, $this->access->permissions($user, $profile)),
            'type' => $profile->type->value,
            'engineLabel' => $profile->type->label(),
            // Explorer: whether databases contain schemas (PostgreSQL) or objects directly.
            'supportsSchemas' => $profile->type->supportsSchemas(),
            'objectTypes' => array_map(static fn (DatabaseObjectType $type): string => $type->value, $profile->type->explorerObjectTypes()),
            'host' => $profile->host,
            'port' => $profile->port,
            'effectivePort' => $profile->type->isFileBased() ? null : ($profile->port ?? $profile->type->defaultPort()),
            'username' => $profile->username,
            'database' => $profile->database,
            // Oracle: whether "database" is a service name or a SID.
            'oracleConnectBy' => $profile->type === DatabaseType::Oracle ? (($profile->options['oracle_connect_by'] ?? null) === 'sid' ? 'sid' : 'service') : null,
            'filePath' => $profile->file_path,
            'sslMode' => $profile->ssl_mode->value,
            // Uploaded TLS files: described, never returned.
            'ssl' => [
                'ca' => $profile->ssl_meta['ca'] ?? null,
                'cert' => $profile->ssl_meta['cert'] ?? null,
                'hasKey' => $profile->hasSslKey(),
            ],
            // SSH tunnel: secrets are only said to exist; the host key by its fingerprint.
            'ssh' => [
                'enabled' => $profile->ssh_enabled,
                'host' => $profile->ssh_host,
                'port' => $profile->ssh_port,
                'username' => $profile->ssh_username,
                'auth' => $profile->ssh_auth,
                'hasPassword' => $profile->hasSshSecret('ssh_password'),
                'hasKey' => $profile->hasSshSecret('ssh_private_key'),
                'hasPassphrase' => $profile->hasSshSecret('ssh_passphrase'),
                'hostKey' => $profile->ssh_host_key === null ? null : [
                    'algorithm' => strtok($profile->ssh_host_key, ' ') ?: null,
                    'fingerprint' => $profile->ssh_host_key_fingerprint,
                ],
            ],
            'connectTimeout' => $profile->connect_timeout,
            'queryTimeout' => $profile->query_timeout,
            'hasPassword' => $profile->hasPassword(),
            'state' => $this->registry->state($user->id, $profile)->toArray(),
            'lastError' => $profile->last_error_code === null ? null : [
                'code' => $profile->last_error_code,
                'message' => $profile->last_error,
            ],
            'serverVersion' => $profile->server_version,
            'lastConnectedAt' => $profile->last_connected_at?->toAtomString(),
            'lastTestedAt' => $profile->last_tested_at?->toAtomString(),
            'createdAt' => $profile->created_at->toAtomString(),
            'updatedAt' => $profile->updated_at->toAtomString(),
        ];
    }

    /**
     * @param  iterable<ConnectionProfile>  $profiles
     * @return list<array<string, mixed>>
     */
    public function collection(User $user, iterable $profiles): array
    {
        $result = [];

        foreach ($profiles as $profile) {
            $result[] = $this->present($user, $profile);
        }

        return $result;
    }

    /**
     * @return array{success: bool, message: string, errorCode: string|null, serverVersion: string|null, latencyMs: float|null, encrypted: bool}
     */
    public function testResult(ConnectionTestResult $result): array
    {
        return [
            'success' => $result->success,
            'message' => $result->message,
            'errorCode' => $result->errorCode,
            'serverVersion' => $result->serverVersion,
            'latencyMs' => $result->latencyMs,
            'encrypted' => $result->encrypted,
            ...($result->hostKey === null ? [] : ['hostKey' => $result->hostKey->toArray()]),
        ];
    }
}
