<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Application roles. Read-only is the default for newly configured users (CLAUDE.md §13.10).
 *
 * defaultPermissions() is the map a fresh install starts from. The live map is stored in the
 * role_permissions table and read through App\Services\Access\RolePermissions (Phase 9A);
 * the Super Administrator always has every permission and is never stored.
 */
enum Role: string
{
    case SuperAdministrator = 'super_admin';
    case Administrator = 'admin';
    case DatabaseAdministrator = 'dba';
    case Developer = 'developer';
    case ReadOnly = 'read_only';

    public static function default(): self
    {
        return self::ReadOnly;
    }

    public function label(): string
    {
        return match ($this) {
            self::SuperAdministrator => 'Super Administrator',
            self::Administrator => 'Administrator',
            self::DatabaseAdministrator => 'Database Administrator',
            self::Developer => 'Developer',
            self::ReadOnly => 'Read-Only User',
        };
    }

    /**
     * The permissions a role starts with on a fresh install.
     *
     * @return list<Permission>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::SuperAdministrator => Permission::cases(),
            self::Administrator => [
                Permission::ManageConnections,
                Permission::ViewStructure,
                Permission::ExecuteSql,
                Permission::ModifyRecords,
                Permission::ModifySchema,
                Permission::ImportData,
                Permission::ExportData,
                Permission::BackupDatabases,
                Permission::RestoreDatabases,
                Permission::ManageUsers,
                Permission::ViewAuditLog,
                Permission::MonitorServers,
                Permission::KillSessions,
            ],
            self::DatabaseAdministrator => [
                Permission::ManageConnections,
                Permission::ViewStructure,
                Permission::ExecuteSql,
                Permission::ModifyRecords,
                Permission::ModifySchema,
                Permission::ImportData,
                Permission::ExportData,
                Permission::BackupDatabases,
                Permission::RestoreDatabases,
                Permission::MonitorServers,
                Permission::KillSessions,
            ],
            self::Developer => [
                Permission::ViewStructure,
                Permission::ExecuteSql,
                Permission::ModifyRecords,
                Permission::ExportData,
            ],
            self::ReadOnly => [
                Permission::ViewStructure,
            ],
        };
    }
}
