<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Data\Database\DriverCapabilities;
use App\Enums\DatabaseType;

/**
 * The contract every database engine driver implements (CLAUDE.md §3).
 *
 * It is composed of three focused contracts so services can depend on only what they
 * use (interface segregation):
 * - ConnectionLifecycleInterface — connect, disconnect, ping, test;
 * - SchemaIntrospectorInterface — databases, schemas, tables, columns, indexes, FKs;
 * - QueryExecutorInterface      — statements, table data paging, identifier quoting.
 *
 * Differences from the example in CLAUDE.md, deliberately:
 * - connect() takes a typed ConnectionConfig (secrets redacted, not serializable) and
 *   returns nothing, so the native handle never leaves the driver;
 * - table-level methods take a TableReference (name + schema + database) because a bare
 *   table name is ambiguous on PostgreSQL, SQL Server and Oracle;
 * - every method returns typed DTOs instead of free-form arrays, so all engines produce
 *   the same shape for the API and UI;
 * - executeQuery() takes QueryOptions (row limit, timeout, read-only).
 *
 * Lifecycle rules:
 * - one instance = one physical connection; DriverRegistry builds a fresh instance each
 *   time and DatabaseConnectionManager decides when to reuse it;
 * - instances are never shared between users;
 * - all failures are DatabaseDriverException subclasses with user-safe messages.
 *
 * Optional, engine-specific abilities (query cancellation, EXPLAIN, DDL generation,
 * backups…) are added as separate interfaces that a driver may also implement, and are
 * advertised through capabilities(). Adding one never changes this interface.
 */
interface DatabaseDriverInterface extends ConnectionLifecycleInterface, QueryExecutorInterface, SchemaIntrospectorInterface
{
    public function type(): DatabaseType;

    /**
     * Features available on the connected server (may depend on its version). Before
     * connect() it returns the engine's baseline features.
     */
    public function capabilities(): DriverCapabilities;
}
