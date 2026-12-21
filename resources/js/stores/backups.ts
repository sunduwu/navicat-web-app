import { defineStore } from 'pinia';
import { ref, shallowRef } from 'vue';
import { usePolledList } from '@/composables/usePolledList';
import { backupsApi } from '@/services/backups';
import { ApiError } from '@/services/http';
import { useMessagesStore } from '@/stores/messages';
import type { BackupPayload, BackupSchedule, BackupTarget, DatabaseBackup, DatabaseRestore, RestorePayload, SchedulePayload } from '@/types/backups';

const isPending = (item: { status: string }): boolean => item.status === 'queued' || item.status === 'running';

/** What the schedule dialog edits: a new schedule of a database, or an existing one. */
export interface ScheduleTarget {
    connectionId: number;
    database: string;
    schema: string | null;
    schedule: BackupSchedule | null;
}

/**
 * Backups kept on the server, the user's restores and the backup schedules (Phase 9B),
 * kept current while one is pending (usePolledList). Each that ends is reported once in
 * the Messages panel.
 */
export const useBackupsStore = defineStore('backups', () => {
    const messages = useMessagesStore();

    function reportBackup(item: DatabaseBackup): void {
        const name = `${item.database} (${item.connectionName})`;

        if (item.status === 'completed') {
            messages.push('success', `Backup finished: ${name}.`);
        } else if (item.status === 'failed') {
            messages.push('error', `Backup failed: ${name}. ${item.error ?? ''}`.trim());
        } else if (item.status === 'cancelled') {
            messages.push('info', `Backup cancelled: ${name}.`);
        }
    }

    function reportRestore(item: DatabaseRestore): void {
        const name = `${item.targetDatabase} (${item.connectionName})`;
        // A restore over the original database made a safety backup: show it.
        void list.refresh();

        if (item.status === 'completed') {
            messages.push('success', `Restore finished: ${name}.`);
        } else if (item.status === 'completed_with_warnings') {
            messages.push('warning', `Restore finished with warnings: ${name}. ${item.warnings.join(' ')}`.trim());
        } else if (item.status === 'failed') {
            messages.push('error', `Restore failed: ${name}. ${item.error ?? ''}`.trim());
        } else if (item.status === 'cancelled') {
            messages.push('info', `Restore cancelled: ${name}.`);
        }
    }

    const list = usePolledList<DatabaseBackup>({ load: backupsApi.list, isPending, report: reportBackup, tab: 'backups', readError: 'Could not read the backups.' });
    const restoreList = usePolledList<DatabaseRestore>({
        load: async () => ({ data: await backupsApi.restores(), worker: list.worker.value }),
        isPending,
        report: reportRestore,
        tab: 'backups',
        readError: 'Could not read the restores.',
    });

    const schedules = ref<BackupSchedule[]>([]);
    const schedulesError = ref<string | null>(null);

    /** The open dialogs. */
    const dialog = shallowRef<BackupTarget | null>(null);
    const restoreDialog = shallowRef<DatabaseBackup | null>(null);
    const scheduleDialog = shallowRef<ScheduleTarget | null>(null);

    async function refresh(): Promise<void> {
        await Promise.all([list.refresh(), restoreList.refresh(), loadSchedules()]);
    }

    async function loadSchedules(): Promise<void> {
        try {
            schedules.value = await backupsApi.schedules();
            schedulesError.value = null;
        } catch (caught) {
            schedulesError.value = caught instanceof ApiError ? caught.message : 'Could not read the backup schedules.';
        }
    }

    function startWatching(): void {
        list.startWatching();
        restoreList.startWatching();
    }

    function stopWatching(): void {
        list.stopWatching();
        restoreList.stopWatching();
    }

    /** @throws ApiError when the server refuses the backup */
    async function start(connectionId: number, payload: BackupPayload): Promise<DatabaseBackup> {
        const item = await backupsApi.create(connectionId, payload);
        list.replace(item);
        void list.refresh();

        return item;
    }

    /** @throws ApiError when the server refuses the restore */
    async function restore(backupId: string, payload: RestorePayload): Promise<DatabaseRestore> {
        const item = await backupsApi.restore(backupId, payload);
        restoreList.replace(item);
        void refresh();

        return item;
    }

    const cancel = (id: string): Promise<void> => list.attempt(async () => list.replace(await backupsApi.cancel(id)));

    const cancelRestore = (id: string): Promise<void> => restoreList.attempt(async () => restoreList.replace(await backupsApi.cancelRestore(id)));

    const remove = (id: string): Promise<void> =>
        list.attempt(async () => {
            await backupsApi.remove(id);
            list.items.value = list.items.value.filter((item) => item.id !== id);
        });

    /** @throws ApiError when the server refuses the schedule */
    async function saveSchedule(target: ScheduleTarget, payload: SchedulePayload): Promise<BackupSchedule> {
        const saved = target.schedule ? await backupsApi.updateSchedule(target.schedule.id, payload) : await backupsApi.createSchedule(target.connectionId, payload);
        schedules.value = target.schedule ? schedules.value.map((known) => (known.id === saved.id ? saved : known)) : [...schedules.value, saved];

        return saved;
    }

    const setScheduleEnabled = (schedule: BackupSchedule, enabled: boolean): Promise<void> =>
        list.attempt(async () => {
            const saved = await backupsApi.updateSchedule(schedule.id, { enabled });
            schedules.value = schedules.value.map((known) => (known.id === saved.id ? saved : known));
        });

    const removeSchedule = (schedule: BackupSchedule, deleteBackups: boolean): Promise<void> =>
        list.attempt(async () => {
            await backupsApi.removeSchedule(schedule.id, deleteBackups);
            schedules.value = schedules.value.filter((known) => known.id !== schedule.id);
            await list.refresh();
        });

    return {
        items: list.items,
        worker: list.worker,
        loaded: list.loaded,
        error: list.error,
        pending: list.pending,
        restores: restoreList.items,
        restoresPending: restoreList.pending,
        refreshRestores: restoreList.refresh,
        schedules,
        schedulesError,
        dialog,
        restoreDialog,
        scheduleDialog,
        refresh,
        startWatching,
        stopWatching,
        openDialog: (target: BackupTarget) => (dialog.value = target),
        closeDialog: () => (dialog.value = null),
        openRestore: (backup: DatabaseBackup) => (restoreDialog.value = backup),
        closeRestore: () => (restoreDialog.value = null),
        openSchedule: (target: ScheduleTarget) => (scheduleDialog.value = target),
        closeSchedule: () => (scheduleDialog.value = null),
        start,
        restore,
        cancel,
        cancelRestore,
        remove,
        saveSchedule,
        setScheduleEnabled,
        removeSchedule,
    };
});
