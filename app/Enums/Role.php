<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Application roles. Read-only is the default for newly configured users (CLAUDE.md §13.10).
 *
 * Phase 1 uses a static role → permission map; Phase 9 will make permissions configurable
 * per user/role in the application database without changing the Gate ability names.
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
     * @return list<Permission>
     */
    public function permissions(): array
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

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
