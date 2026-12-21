import { usePage } from '@inertiajs/vue3';
import type { DatabaseEngine } from '@/types';
import type { BackupContent, BackupTable } from '@/types/backups';

export const BACKUP_HINT = 'Requires the “Backup databases” permission';
export const RESTORE_HINT = 'Requires the “Restore databases” permission';

/** Engines whose backups restore into each other (as EngineFamily on the server). */
const FAMILIES: Record<string, string> = { mysql: 'mysql', mariadb: 'mysql', pgsql: 'pgsql', cockroachdb: 'cockroachdb', sqlite: 'sqlite' };

export function engineFamily(type: string | undefined): string | null {
    return type === undefined ? null : (FAMILIES[type] ?? null);
}

/** Why an engine's backups cannot be made (its tools, or the engine itself), or null. */
export function backupHint(type: string | undefined, engines: DatabaseEngine[]): string | null {
    const engine = engines.find((candidate) => candidate.type === type);

    if (engine?.backup === undefined) {
        return engineFamily(type) === null ? 'Backups are not available for this engine.' : null;
    }

    return engine.backup.available ? null : (engine.backup.reason ?? `Backups are not available for ${engine.label}.`);
}

const pad = (value: number): string => String(value).padStart(2, '0');

/** "<source>_restored_<yyyymmdd_hhmm>", in local time. */
export function defaultRestoreName(source: string, now: Date = new Date()): string {
    const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}_${pad(now.getHours())}${pad(now.getMinutes())}`;

    return `${source}_restored_${stamp}`;
}

export const CONTENT_LABELS: Record<BackupContent, string> = { both: 'Structure and data', structure: 'Structure only', data: 'Data only' };

const PHASES: Record<string, string> = {
    dumping: 'Writing the backup',
    copying: 'Copying the database file',
    restoring: 'Restoring',
    safety_backup: 'Backing up the current database first',
    emptying: 'Emptying the tables',
    creating: 'Creating the database',
};

export function phaseLabel(phase: string | null): string {
    return phase === null ? '' : (PHASES[phase] ?? phase);
}

export function scopeLabel(tables: BackupTable[] | null): string {
    if (tables === null || tables.length === 0) {
        return 'Whole database';
    }

    const names = tables.map((table) => (table.schema ? `${table.schema}.${table.name}` : table.name));

    return names.length <= 3 ? names.join(', ') : `${names.slice(0, 3).join(', ')} and ${names.length - 3} more`;
}

export const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

const ENGINE_LABELS: Record<string, string> = { mysql: 'MySQL', mariadb: 'MariaDB', pgsql: 'PostgreSQL', cockroachdb: 'CockroachDB', sqlite: 'SQLite', sqlsrv: 'SQL Server', oracle: 'Oracle Database' };

export function engineLabel(type: string): string {
    return ENGINE_LABELS[type] ?? type;
}

/** The account's own permissions; none outside an Inertia page (unit tests). */
export function accountPermissions(): string[] {
    try {
        return usePage()?.props?.auth?.permissions ?? [];
    } catch {
        return [];
    }
}

/** The engines the page shares; none outside an Inertia page (unit tests). */
export function pageEngines(): DatabaseEngine[] {
    try {
        return (usePage()?.props as { engines?: DatabaseEngine[] } | undefined)?.engines ?? [];
    } catch {
        return [];
    }
}

/** The version a tool reports: MariaDB's clients name the server release after "Distrib". */
export function toolVersion(output: string | null): string | null {
    if (output === null) {
        return null;
    }

    return output.match(/Distrib\s+(\d+(?:\.\d+)+)/)?.[1] ?? output.match(/(\d+(?:\.\d+)+)/)?.[1] ?? null;
}
