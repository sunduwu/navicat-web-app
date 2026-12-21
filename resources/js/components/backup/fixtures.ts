import type { ConnectionProfile } from '@/types';
import type { BackupSchedule, DatabaseBackup } from '@/types/backups';

/** Test data for the backup specs. */
export function backupItem(overrides: Partial<DatabaseBackup> = {}): DatabaseBackup {
    return {
        id: 'b1',
        connection: { id: 4, name: 'Local' },
        connectionName: 'Local',
        engine: 'mariadb',
        serverVersion: '10.4.32-MariaDB',
        database: 'shop',
        tables: null,
        content: 'both',
        kind: 'manual',
        status: 'completed',
        phase: null,
        currentObject: null,
        bytes: 2 * 1024 * 1024,
        errorCode: null,
        error: null,
        createdBy: { id: 1, name: 'Ana' },
        scheduleId: null,
        tool: 'mysqldump',
        toolVersion: '10.4.32',
        createdAt: '2026-12-21T14:00:00+00:00',
        startedAt: '2026-12-21T14:00:01+00:00',
        finishedAt: '2026-12-21T14:05:00+00:00',
        expiresAt: null,
        cancelRequested: false,
        canDownload: true,
        canDelete: true,
        canRestore: true,
        ...overrides,
    };
}

export function scheduleItem(overrides: Partial<BackupSchedule> = {}): BackupSchedule {
    return {
        id: 3,
        connectionId: 4,
        database: 'shop',
        tables: null,
        content: 'both',
        frequency: 'daily',
        weekday: null,
        time: '02:00',
        keepLast: 7,
        keepDays: null,
        enabled: true,
        createdBy: { id: 1, name: 'Ana' },
        lastRunAt: null,
        lastStatus: null,
        nextRunAt: '2026-12-23T02:00:00+00:00',
        ...overrides,
    };
}

export function profile(id: number, type: string, permissions: string[], name = `Conn ${id}`): ConnectionProfile {
    return { id, name, type, supportsSchemas: type === 'pgsql', permissions, state: { status: 'connected' } } as unknown as ConnectionProfile;
}
