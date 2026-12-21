import type { ExportWorker } from '@/types/exports';

export type BackupContent = 'both' | 'structure' | 'data';
export type BackupKind = 'manual' | 'scheduled' | 'safety';
export type BackupStatus = 'queued' | 'running' | 'completed' | 'failed' | 'cancelled';
export type RestoreMode = 'new' | 'original';
export type RestoreStatus = 'queued' | 'running' | 'completed' | 'completed_with_warnings' | 'failed' | 'cancelled';
export type ScheduleFrequency = 'daily' | 'weekly';

/** A table of a backup's scope. */
export interface BackupTable {
    schema: string | null;
    name: string;
}

/** A backup kept on the server, as BackupPresenter shows it (never its file path). */
export interface DatabaseBackup {
    id: string;
    connection: { id: number; name: string } | null;
    connectionName: string;
    engine: string;
    serverVersion: string | null;
    database: string;
    /** Null: the whole database. */
    tables: BackupTable[] | null;
    content: BackupContent;
    kind: BackupKind;
    status: BackupStatus;
    phase: string | null;
    currentObject: string | null;
    bytes: number;
    errorCode: string | null;
    error: string | null;
    createdBy: { id: number; name: string };
    scheduleId: number | null;
    tool: string | null;
    toolVersion: string | null;
    createdAt: string;
    startedAt: string | null;
    finishedAt: string | null;
    expiresAt: string | null;
    cancelRequested: boolean;
    canDownload: boolean;
    canDelete: boolean;
    canRestore: boolean;
}

export interface DatabaseRestore {
    id: string;
    backupId: string;
    backup: { database: string; engine: string; content: BackupContent };
    connection: { id: number; name: string } | null;
    connectionName: string;
    targetDatabase: string;
    mode: RestoreMode;
    keepOwners: boolean;
    safetyBackupId: string | null;
    status: RestoreStatus;
    phase: string | null;
    currentObject: string | null;
    bytes: number;
    warnings: string[];
    errorCode: string | null;
    error: string | null;
    createdAt: string;
    startedAt: string | null;
    finishedAt: string | null;
    cancelRequested: boolean;
}

export interface BackupSchedule {
    id: number;
    connectionId: number;
    database: string;
    tables: BackupTable[] | null;
    content: BackupContent;
    frequency: ScheduleFrequency;
    /** ISO day, 1 = Monday (weekly schedules). */
    weekday: number | null;
    /** "HH:MM" in the server's timezone. */
    time: string;
    keepLast: number | null;
    keepDays: number | null;
    enabled: boolean;
    createdBy: { id: number; name: string };
    lastRunAt: string | null;
    lastStatus: string | null;
    nextRunAt: string | null;
}

export interface BackupList {
    data: DatabaseBackup[];
    worker: ExportWorker;
}

export interface BackupPayload {
    database: string;
    tables: BackupTable[];
    content: BackupContent;
}

export interface RestorePayload {
    connection: number;
    mode: RestoreMode;
    database: string;
    confirmation?: string;
    keep_owners: boolean;
}

export interface SchedulePayload {
    database: string;
    tables: BackupTable[] | null;
    content: BackupContent;
    frequency: ScheduleFrequency;
    weekday: number | null;
    time: string;
    keep_last: number | null;
    keep_days: number | null;
    enabled?: boolean;
}

/** What the backup dialog is opened for: a database of a connection. */
export interface BackupTarget {
    connectionId: number;
    database: string;
    /** Engines with schemas: where the table checklist starts. */
    schema: string | null;
}

/** How an engine's backups are made, as the server's engine catalog says. */
export interface EngineBackup {
    available: boolean;
    reason: string | null;
    tools: { tool: string; found: boolean; version: string | null }[];
}
