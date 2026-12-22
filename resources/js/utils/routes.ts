/**
 * Application URLs used by the client. Kept in one place so that renaming a route
 * only requires one change here (mirrors routes/web.php and routes/api.php).
 */
export const routes = {
    workspace: () => '/',
    login: () => '/login',
    loginStore: () => '/login',
    logout: () => '/logout',
    settingsPassword: () => '/settings/password',

    /** A link the browser follows itself, so the file is never held in memory. */
    exportDownload: (id: string) => `/api/exports/${encodeURIComponent(id)}/download`,
    importRejected: (id: string) => `/api/imports/${encodeURIComponent(id)}/rejected`,
    backupDownload: (id: string) => `/api/backups/${encodeURIComponent(id)}/download`,

    /** Relative to the API client's base URL (/api). */
    api: {
        connections: () => '/connections',
        connection: (id: number) => `/connections/${encodeURIComponent(String(id))}`,
        testSettings: () => '/connections/test',
        explorer: (id: number, endpoint: 'databases' | 'schemas' | 'objects' | 'routines' | 'triggers' | 'structure' | 'definition' | 'search' | 'refresh') =>
            `/connections/${encodeURIComponent(String(id))}/explorer/${endpoint}`,
        query: (id: number) => `/connections/${encodeURIComponent(String(id))}/query`,
        cancelQuery: (id: number, runId: string) =>
            `/connections/${encodeURIComponent(String(id))}/query/${encodeURIComponent(runId)}/cancel`,
        queryHistory: () => '/query-history',
        queryHistoryEntry: (id: number) => `/query-history/${encodeURIComponent(String(id))}`,
        savedQueries: () => '/saved-queries',
        savedQuery: (id: number) => `/saved-queries/${encodeURIComponent(String(id))}`,
        dataRows: (id: number) => `/connections/${encodeURIComponent(String(id))}/data/rows`,
        dataCount: (id: number) => `/connections/${encodeURIComponent(String(id))}/data/count`,
        dataChanges: (id: number) => `/connections/${encodeURIComponent(String(id))}/data/changes`,
        schemaTable: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/table`,
        schemaPreview: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/table/preview`,
        schemaApply: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/table/apply`,
        schemaAction: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/table/action`,
        object: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/object`,
        objectPreview: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/object/preview`,
        objectApply: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/object/apply`,
        objectAction: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/object/action`,
        objectMaintenance: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/object/maintenance`,
        objectRun: (id: number) => `/connections/${encodeURIComponent(String(id))}/schema/object/run`,
        createExport: (id: number) => `/connections/${encodeURIComponent(String(id))}/exports`,
        exports: () => '/exports',
        export: (id: string) => `/exports/${encodeURIComponent(id)}`,
        cancelExport: (id: string) => `/exports/${encodeURIComponent(id)}/cancel`,
        createImport: (id: number) => `/connections/${encodeURIComponent(String(id))}/imports`,
        imports: () => '/imports',
        import: (id: string) => `/imports/${encodeURIComponent(id)}`,
        importFile: (id: string) => `/imports/${encodeURIComponent(id)}/file`,
        inspectImport: (id: string) => `/imports/${encodeURIComponent(id)}/inspect`,
        startImport: (id: string) => `/imports/${encodeURIComponent(id)}/start`,
        cancelImport: (id: string) => `/imports/${encodeURIComponent(id)}/cancel`,
        createBackup: (id: number) => `/connections/${encodeURIComponent(String(id))}/backups`,
        backups: () => '/backups',
        backup: (id: string) => `/backups/${encodeURIComponent(id)}`,
        cancelBackup: (id: string) => `/backups/${encodeURIComponent(id)}/cancel`,
        restoreBackup: (id: string) => `/backups/${encodeURIComponent(id)}/restore`,
        restores: () => '/restores',
        cancelRestore: (id: string) => `/restores/${encodeURIComponent(id)}/cancel`,
        createBackupSchedule: (id: number) => `/connections/${encodeURIComponent(String(id))}/backup-schedules`,
        backupSchedules: () => '/backup-schedules',
        monitor: (id: number, path: string) => `/connections/${encodeURIComponent(String(id))}/monitor/${path}`,
        backupSchedule: (id: number) => `/backup-schedules/${encodeURIComponent(String(id))}`,
    },
} as const;
