import { http, request } from '@/services/http';
import type { BackupList, BackupPayload, BackupSchedule, DatabaseBackup, DatabaseRestore, RestorePayload, SchedulePayload } from '@/types/backups';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

/**
 * Client for the backups API (Phase 9B). Files are downloaded with a plain link
 * (routes.backupDownload), never through this client.
 */
export const backupsApi = {
    list: (): Promise<BackupList> => request<BackupList>(() => http.get(routes.api.backups())),

    create: async (connectionId: number, payload: BackupPayload): Promise<DatabaseBackup> =>
        (await request<Envelope<DatabaseBackup>>(() => http.post(routes.api.createBackup(connectionId), payload))).data,

    cancel: async (id: string): Promise<DatabaseBackup> => (await request<Envelope<DatabaseBackup>>(() => http.post(routes.api.cancelBackup(id)))).data,

    remove: async (id: string): Promise<void> => {
        await request(() => http.delete(routes.api.backup(id)));
    },

    restore: async (id: string, payload: RestorePayload): Promise<DatabaseRestore> =>
        (await request<Envelope<DatabaseRestore>>(() => http.post(routes.api.restoreBackup(id), payload))).data,

    restores: async (): Promise<DatabaseRestore[]> => (await request<Envelope<DatabaseRestore[]>>(() => http.get(routes.api.restores()))).data,

    cancelRestore: async (id: string): Promise<DatabaseRestore> => (await request<Envelope<DatabaseRestore>>(() => http.post(routes.api.cancelRestore(id)))).data,

    schedules: async (): Promise<BackupSchedule[]> => (await request<Envelope<BackupSchedule[]>>(() => http.get(routes.api.backupSchedules()))).data,

    createSchedule: async (connectionId: number, payload: SchedulePayload): Promise<BackupSchedule> =>
        (await request<Envelope<BackupSchedule>>(() => http.post(routes.api.createBackupSchedule(connectionId), payload))).data,

    updateSchedule: async (id: number, payload: Partial<SchedulePayload>): Promise<BackupSchedule> =>
        (await request<Envelope<BackupSchedule>>(() => http.put(routes.api.backupSchedule(id), payload))).data,

    removeSchedule: async (id: number, deleteBackups: boolean): Promise<void> => {
        await request(() => http.delete(routes.api.backupSchedule(id), { params: { delete_backups: deleteBackups ? 1 : 0 } }));
    },
};
