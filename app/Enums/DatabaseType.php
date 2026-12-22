<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Backup\BackupTool;

/**
 * Database engines the platform targets (CLAUDE.md §3).
 *
 * This enum only describes static engine characteristics. Whether an engine is
 * actually usable is decided at runtime by the DriverRegistry (a driver class must be
 * registered) and by the presence of the required PHP extension.
 */
enum DatabaseType: string
{
    case MySQL = 'mysql';
    case MariaDB = 'mariadb';
    case PostgreSQL = 'pgsql';
    case SQLServer = 'sqlsrv';
    case SQLite = 'sqlite';
    case Oracle = 'oracle';
    case CockroachDB = 'cockroachdb';

    public function label(): string
    {
        return match ($this) {
            self::MySQL => 'MySQL',
            self::MariaDB => 'MariaDB',
            self::PostgreSQL => 'PostgreSQL',
            self::SQLServer => 'Microsoft SQL Server',
            self::SQLite => 'SQLite',
            self::Oracle => 'Oracle Database',
            self::CockroachDB => 'CockroachDB',
        };
    }

    public function defaultPort(): ?int
    {
        return match ($this) {
            self::MySQL, self::MariaDB => 3306,
            self::PostgreSQL => 5432,
            self::SQLServer => 1433,
            self::SQLite => null,
            self::Oracle => 1521,
            self::CockroachDB => 26257,
        };
    }

    /**
     * TLS modes a connection may use, each proven against a real server (Phase 8A).
     * MySQL/MariaDB have no verify_ca: mysqlnd always checks the host name when it
     * verifies a certificate.
     *
     * @return list<SslMode>
     */
    public function sslModes(): array
    {
        return match ($this) {
            self::PostgreSQL, self::CockroachDB => SslMode::cases(),
            self::MySQL, self::MariaDB => [SslMode::Disable, SslMode::Prefer, SslMode::Require, SslMode::VerifyFull],
            self::SQLServer => [SslMode::Disable, SslMode::Require, SslMode::VerifyFull],
            self::SQLite => [SslMode::Disable],
            // TCPS needs an Oracle wallet: no TLS here; the SSH tunnel is the encrypted path.
            self::Oracle => [SslMode::Disable],
        };
    }

    /**
     * Whether verify_full can check the server's name through an SSH tunnel. The driver
     * connects to the tunnel's local end: only libpq takes the name to check apart from
     * the address (host + hostaddr).
     */
    public function verifiesNameThroughTunnel(): bool
    {
        return in_array($this, [self::PostgreSQL, self::CockroachDB], true);
    }

    /** Why verify_full is refused through an SSH tunnel on engines that cannot do it. */
    public const TUNNEL_VERIFY_FULL_MESSAGE = 'Verifying the server\'s name is not possible through an SSH tunnel on this engine: choose require instead.';

    /**
     * Whether uploaded CA / client certificate / key files are used. SQL Server verifies
     * against the system trust store (ODBC Driver 17 takes no CA file).
     */
    public function acceptsTlsFiles(): bool
    {
        return in_array($this, [self::PostgreSQL, self::CockroachDB, self::MySQL, self::MariaDB], true);
    }

    /**
     * Whether a user's statement can run read-only (a read-only transaction or session).
     * SQL Server has neither, so its query results cannot be exported (exports run read-only).
     */
    public function runsReadOnlyQueries(): bool
    {
        return $this !== self::SQLServer;
    }

    /**
     * The TLS mode of a new connection: prefer where the engine offers it, else require
     * (every SQL Server has a certificate), else disable.
     */
    public function defaultSslMode(): SslMode
    {
        $modes = $this->sslModes();

        return match (true) {
            in_array(SslMode::Prefer, $modes, true) => SslMode::Prefer,
            in_array(SslMode::Require, $modes, true) => SslMode::Require,
            default => SslMode::Disable,
        };
    }

    /**
     * PHP extension the driver depends on.
     */
    public function requiredExtension(): string
    {
        return match ($this) {
            self::MySQL, self::MariaDB => 'pdo_mysql',
            self::PostgreSQL, self::CockroachDB => 'pdo_pgsql',
            self::SQLServer => 'pdo_sqlsrv',
            self::SQLite => 'pdo_sqlite',
            self::Oracle => 'pdo_oci',
        };
    }

    /**
     * Roadmap phase in which the driver is scheduled (CLAUDE.md §20).
     */
    public function plannedPhase(): int
    {
        return match ($this) {
            self::MySQL, self::MariaDB, self::PostgreSQL, self::SQLite => 2,
            self::SQLServer, self::Oracle, self::CockroachDB => 8,
        };
    }

    public function isFileBased(): bool
    {
        return $this === self::SQLite;
    }

    /**
     * Whether a connection is bound to ONE database, so browsing another database needs
     * its own connection (PostgreSQL, CockroachDB). MySQL-family connections can read
     * any database's catalogue; SQLite has a single file.
     */
    /**
     * Whether a connection selects its default database when it opens (MySQL dbname,
     * PostgreSQL database). The SQL editor then opens one connection per database. On
     * the others (SQLite files, Oracle services) the database is fixed by the profile.
     */
    public function selectsDatabaseOnConnect(): bool
    {
        return match ($this) {
            self::MySQL, self::MariaDB, self::PostgreSQL, self::CockroachDB, self::SQLServer => true,
            self::SQLite, self::Oracle => false,
        };
    }

    /**
     * Whether the driver has been run against a real server of this engine. Oracle was
     * built without one (Phase 8C): the app says so wherever the engine is chosen.
     */
    public function verifiedOnRealServer(): bool
    {
        return $this !== self::Oracle;
    }

    /**
     * Features the app has for other engines but not yet for this one (Phase 8C: Oracle
     * is core only). The UI marks or hides them; the services refuse them anyway.
     *
     * @return list<'designer'|'objectEditor'|'export'|'import'>
     */
    public function closedFeatures(): array
    {
        return $this === self::Oracle ? ['designer', 'objectEditor', 'export', 'import'] : [];
    }

    /**
     * Whether DB Studio can back this engine up (Phase 9B). SQL Server writes its backups
     * on the database server's own disk; Oracle needs Data Pump on the server.
     */
    public function supportsBackup(): bool
    {
        return $this !== self::SQLServer && $this !== self::Oracle;
    }

    public function backupUnavailableReason(): ?string
    {
        return match ($this) {
            self::SQLServer => 'SQL Server backups are written by the server itself and are not available in DB Studio.',
            self::Oracle => 'Oracle backups need Data Pump on the server and are not available in DB Studio.',
            default => null,
        };
    }

    /** Why the server monitor (Phase 9C) is not there for this engine, or null when it is. */
    public function monitorUnavailableReason(): ?string
    {
        return $this === self::SQLite ? 'SQLite has no server to monitor.' : null;
    }

    /**
     * The tools a backup and restore of this engine run, backup tool first. SQLite and
     * CockroachDB backups are built in.
     *
     * @return list<BackupTool>
     */
    public function backupTools(): array
    {
        return match ($this) {
            self::MySQL, self::MariaDB => [BackupTool::MySqlDump, BackupTool::MySql],
            self::PostgreSQL => [BackupTool::PgDump, BackupTool::PgRestore],
            default => [],
        };
    }

    public function databaseBoundConnections(): bool
    {
        return $this === self::PostgreSQL || $this === self::CockroachDB;
    }

    /**
     * Whether the engine has a schema level between database and objects.
     */
    public function supportsSchemas(): bool
    {
        return match ($this) {
            self::PostgreSQL, self::SQLServer, self::Oracle, self::CockroachDB => true,
            self::MySQL, self::MariaDB, self::SQLite => false,
        };
    }

    /**
     * Object categories the explorer may show for this engine.
     *
     * @return list<DatabaseObjectType>
     */
    public function supportedObjectTypes(): array
    {
        return match ($this) {
            self::MySQL, self::MariaDB => [
                DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::Procedure,
                DatabaseObjectType::Function, DatabaseObjectType::Trigger, DatabaseObjectType::Event,
            ],
            self::PostgreSQL => [
                DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::MaterializedView,
                DatabaseObjectType::Function, DatabaseObjectType::Procedure, DatabaseObjectType::Trigger,
                DatabaseObjectType::Sequence,
            ],
            self::SQLServer => [
                DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::Procedure,
                DatabaseObjectType::Function, DatabaseObjectType::Trigger, DatabaseObjectType::Sequence,
            ],
            self::SQLite => [
                DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::Trigger,
            ],
            self::Oracle => [
                DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::MaterializedView,
                DatabaseObjectType::Procedure, DatabaseObjectType::Function, DatabaseObjectType::Package,
                DatabaseObjectType::Trigger, DatabaseObjectType::Sequence,
            ],
            self::CockroachDB => [
                DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::MaterializedView,
                DatabaseObjectType::Function, DatabaseObjectType::Sequence,
            ],
        };
    }

    /**
     * Object groups the explorer lists for this engine (Phase 3): the supported types
     * the drivers can introspect, in display order. Events, sequences and packages are
     * not listed yet.
     *
     * @return list<DatabaseObjectType>
     */
    public function explorerObjectTypes(): array
    {
        $listed = [
            DatabaseObjectType::Table, DatabaseObjectType::View, DatabaseObjectType::MaterializedView,
            DatabaseObjectType::Procedure, DatabaseObjectType::Function, DatabaseObjectType::Trigger,
        ];

        return array_values(array_filter($listed, fn (DatabaseObjectType $type): bool => in_array($type, $this->supportedObjectTypes(), true)));
    }
}
