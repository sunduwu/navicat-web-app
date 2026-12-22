<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Fine-grained capabilities checked through Laravel Gates.
 *
 * Each case value doubles as the Gate ability name, e.g. Gate::allows('sql.execute').
 */
enum Permission: string
{
    case ManageConnections = 'connections.manage';
    case ViewStructure = 'structure.view';
    case ExecuteSql = 'sql.execute';
    case ModifyRecords = 'records.modify';
    case ModifySchema = 'schema.modify';
    case ImportData = 'data.import';
    case ExportData = 'data.export';
    case BackupDatabases = 'database.backup';
    case RestoreDatabases = 'database.restore';
    case ManageUsers = 'users.manage';
    case ViewAuditLog = 'audit.view';
    case MonitorServers = 'server.monitor';
    case KillSessions = 'server.kill';

    public function label(): string
    {
        return match ($this) {
            self::ManageConnections => 'Manage connections',
            self::ViewStructure => 'View database structures',
            self::ExecuteSql => 'Execute SQL',
            self::ModifyRecords => 'Modify records',
            self::ModifySchema => 'Modify schemas',
            self::ImportData => 'Import data',
            self::ExportData => 'Export data',
            self::BackupDatabases => 'Backup databases',
            self::RestoreDatabases => 'Restore databases',
            self::ManageUsers => 'Manage users',
            self::ViewAuditLog => 'View audit log',
            self::MonitorServers => 'Monitor servers',
            self::KillSessions => 'Stop queries and sessions',
        };
    }
}
