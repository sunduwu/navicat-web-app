<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\SchemaInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Metadata\TriggerInfo;
use App\Enums\DatabaseObjectType;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\NotConnectedException;
use App\Models\ConnectionProfile;
use App\Models\User;

/**
 * Metadata of a connected profile, read through its engine's driver.
 *
 * Callers must have authorized the user for the profile (ConnectionProfilePolicy).
 * The profile must be in the "connected" state for that user; the live connection is
 * (re)opened lazily for the current request. Exposed by the explorer API
 * (ExplorerController), which caches the presented results in MetadataCache.
 */
final class DatabaseMetadataService
{
    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly DatabaseConnectionRegistry $registry,
        private readonly ConnectionConfigFactory $configs,
    ) {}

    /**
     * @return list<DatabaseInfo>
     *
     * @throws DatabaseDriverException
     */
    public function databases(User $user, ConnectionProfile $profile): array
    {
        return $this->driver($user, $profile)->getDatabases();
    }

    /**
     * @return list<SchemaInfo>
     *
     * @throws DatabaseDriverException
     */
    public function schemas(User $user, ConnectionProfile $profile, string $database): array
    {
        return $this->driver($user, $profile, $database)->getSchemas($database);
    }

    /**
     * @return list<TableInfo>
     *
     * @throws DatabaseDriverException
     */
    public function tables(User $user, ConnectionProfile $profile, string $database, ?string $schema = null): array
    {
        return $this->driver($user, $profile, $database)->getTables($database, $schema);
    }

    /**
     * @return list<ColumnInfo>
     *
     * @throws DatabaseDriverException
     */
    public function columns(User $user, ConnectionProfile $profile, TableReference $table): array
    {
        return $this->driver($user, $profile, $table->database)->getColumns($table);
    }

    /**
     * @return list<IndexInfo>
     *
     * @throws DatabaseDriverException
     */
    public function indexes(User $user, ConnectionProfile $profile, TableReference $table): array
    {
        return $this->driver($user, $profile, $table->database)->getIndexes($table);
    }

    /**
     * @return list<ForeignKeyInfo>
     *
     * @throws DatabaseDriverException
     */
    public function foreignKeys(User $user, ConnectionProfile $profile, TableReference $table): array
    {
        return $this->driver($user, $profile, $table->database)->getForeignKeys($table);
    }

    /**
     * @return list<RoutineInfo>
     *
     * @throws DatabaseDriverException
     */
    public function routines(User $user, ConnectionProfile $profile, string $database, ?string $schema = null): array
    {
        return $this->driver($user, $profile, $database)->getRoutines($database, $schema);
    }

    /**
     * @return list<TriggerInfo>
     *
     * @throws DatabaseDriverException
     */
    public function triggers(User $user, ConnectionProfile $profile, string $database, ?string $schema = null): array
    {
        return $this->driver($user, $profile, $database)->getTriggers($database, $schema);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function routineDefinition(User $user, ConnectionProfile $profile, string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        return $this->driver($user, $profile, $database)->getRoutineDefinition($database, $schema, $kind, $specificName);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function triggerDefinition(User $user, ConnectionProfile $profile, string $database, ?string $schema, string $table, string $name): ?string
    {
        return $this->driver($user, $profile, $database)->getTriggerDefinition($database, $schema, $table, $name);
    }

    /**
     * The profile must be connected for this user; records activity on it. Called
     * before every metadata read, including reads answered from the cache.
     *
     * @throws NotConnectedException
     */
    public function ensureConnected(User $user, ConnectionProfile $profile): void
    {
        if (! $this->registry->isConnected($user->id, $profile)) {
            throw new NotConnectedException('Connect to this connection first.');
        }

        $this->registry->touch($user->id, $profile);
    }

    /**
     * @throws DatabaseDriverException
     */
    private function driver(User $user, ConnectionProfile $profile, ?string $database = null): DatabaseDriverInterface
    {
        $this->ensureConnected($user, $profile);

        // Engines that bind a connection to one database (PostgreSQL) get a connection
        // per database; the others reuse the profile's connection.
        $bindDatabase = $database !== null && $profile->type->databaseBoundConnections() ? $database : null;

        return $this->connections->connection($this->configs->fromProfile($profile), $bindDatabase);
    }
}
