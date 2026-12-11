<?php

declare(strict_types=1);

namespace App\Contracts\Database;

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

/**
 * Read-only metadata queries. Each driver uses its engine's own catalogue
 * (information_schema, pg_catalog, sys.*, ALL_* views, sqlite_master…); no assumption
 * that one engine's metadata SQL works on another.
 *
 * Methods return lists ordered by name (columns: by ordinal position). They must use
 * bound parameters for every name and never build catalogue queries by concatenation.
 *
 * Engines that cannot read another database from the current session (PostgreSQL,
 * CockroachDB) throw DatabaseDriverException when asked about a database other than the
 * connected one; DatabaseConnectionManager::connection($config, $database) provides a
 * connection per database.
 */
interface SchemaIntrospectorInterface
{
    /**
     * @return list<DatabaseInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getDatabases(): array;

    /**
     * Returns an empty list for engines without schemas (see DriverFeature::Schemas).
     *
     * @return list<SchemaInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getSchemas(string $database): array;

    /**
     * Tables, views and materialized views (TableInfo::$kind tells them apart).
     *
     * @return list<TableInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getTables(string $database, ?string $schema = null): array;

    /**
     * @return list<ColumnInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getColumns(TableReference $table): array;

    /**
     * @return list<IndexInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getIndexes(TableReference $table): array;

    /**
     * Outgoing foreign keys of the table.
     *
     * @return list<ForeignKeyInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getForeignKeys(TableReference $table): array;

    /**
     * Stored procedures and functions (not aggregates). Empty for engines without them.
     *
     * @return list<RoutineInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getRoutines(string $database, ?string $schema = null): array;

    /**
     * @return list<TriggerInfo>
     *
     * @throws DatabaseDriverException
     */
    public function getTriggers(string $database, ?string $schema = null): array;

    /**
     * The routine's CREATE statement. Null when it does not exist; an empty string when
     * it exists but the account may not read its body.
     *
     * @param  DatabaseObjectType  $kind  Procedure or Function.
     *
     * @throws DatabaseDriverException
     */
    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string;

    /**
     * The trigger's CREATE statement, or null when it does not exist.
     *
     * @throws DatabaseDriverException
     */
    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string;
}
