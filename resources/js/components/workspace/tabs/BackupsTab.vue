<script setup lang="ts">
import {
    ArchiveRestore,
    Ban,
    CalendarClock,
    CircleCheck,
    CircleX,
    Clock,
    Download,
    HardDrive,
    LoaderCircle,
    Pause,
    Pencil,
    Play,
    Plus,
    RefreshCw,
    Trash2,
    TriangleAlert,
} from 'lucide-vue-next';
import { computed, onMounted, ref, shallowRef, type Component } from 'vue';
import { profileCan } from '@/composables/useConnectionPermissions';
import { useBackupsStore } from '@/stores/backups';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import type { BackupKind, BackupSchedule, DatabaseBackup, DatabaseRestore } from '@/types/backups';
import type { WorkspaceTab } from '@/types/workspace';
import { CONTENT_LABELS, WEEKDAYS, accountPermissions, engineLabel, phaseLabel, scopeLabel } from '@/utils/backups';
import { formatBytes } from '@/utils/resultFormat';
import { routes } from '@/utils/routes';

/** Backups kept on the server, the user's restores and the backup schedules (Phase 9B). */
defineProps<{ tab: WorkspaceTab }>();

const backups = useBackupsStore();
const connections = useConnectionsStore();
const layout = useLayoutStore();
const refreshing = ref(false);
/** Rows whose request is on its way. */
const busy = ref(new Set<string>());
const pendingDelete = shallowRef<DatabaseBackup | null>(null);
const pendingScheduleDelete = shallowRef<BackupSchedule | null>(null);
const deleteScheduleBackups = ref(false);

const STATUS: Record<string, { label: string; icon: Component; class: string }> = {
    queued: { label: 'Waiting', icon: Clock, class: 'text-fg-muted' },
    running: { label: 'Running', icon: LoaderCircle, class: 'text-accent' },
    completed: { label: 'Completed', icon: CircleCheck, class: 'text-success' },
    completed_with_warnings: { label: 'Completed with warnings', icon: TriangleAlert, class: 'text-warning' },
    failed: { label: 'Failed', icon: CircleX, class: 'text-danger' },
    cancelled: { label: 'Cancelled', icon: Ban, class: 'text-fg-muted' },
};

const KINDS: Record<BackupKind, string> = { manual: 'Manual', scheduled: 'Scheduled', safety: 'Safety (before a restore)' };

const isPending = (item: { status: string }): boolean => item.status === 'queued' || item.status === 'running';

function statusLabel(item: DatabaseBackup | DatabaseRestore): string {
    if (isPending(item) && item.cancelRequested) {
        return 'Cancelling…';
    }

    return item.status === 'queued' && backups.loaded && backups.worker.status === 'offline' ? 'Waiting: no worker is running' : (STATUS[item.status]?.label ?? item.status);
}

function progress(item: DatabaseBackup | DatabaseRestore): string {
    if (!isPending(item)) {
        return '';
    }

    return [phaseLabel(item.phase), item.currentObject, item.bytes > 0 ? formatBytes(item.bytes) : ''].filter(Boolean).join(' · ');
}

const time = (value: string | null): string => (value === null ? '' : new Date(value).toLocaleString());

const recentRestores = computed(() => backups.restores.slice(0, 10));

function when(schedule: BackupSchedule): string {
    return schedule.frequency === 'weekly' ? `Weekly on ${WEEKDAYS[(schedule.weekday ?? 1) - 1]} at ${schedule.time}` : `Daily at ${schedule.time}`;
}

function retention(schedule: BackupSchedule): string {
    const rules = [schedule.keepLast !== null ? `Keep the last ${schedule.keepLast}` : '', schedule.keepDays !== null ? `${schedule.keepLast !== null ? 'for' : 'Keep for'} ${schedule.keepDays} days` : ''];

    return rules.filter(Boolean).join(', ');
}

/** The database selected in the explorer, for a new schedule. */
const scheduleTarget = computed(() => {
    const location = layout.explorerSelection?.location;
    const profile = location ? connections.byId(location.connectionId) : undefined;

    return profile?.state.status === 'connected' && location?.database !== undefined && profileCan(profile, accountPermissions(), 'database.backup')
        ? { connectionId: profile.id, database: location.database, schema: profile.supportsSchemas ? (location.schema ?? null) : null }
        : null;
});

const connectionName = (id: number): string => connections.byId(id)?.name ?? '';

async function refresh(): Promise<void> {
    refreshing.value = true;
    await backups.refresh();
    refreshing.value = false;
}

async function act(id: string, action: () => Promise<void>): Promise<void> {
    if (busy.value.has(id)) {
        return;
    }

    busy.value.add(id);

    try {
        await action();
    } finally {
        busy.value.delete(id);
    }
}

async function confirmDelete(): Promise<void> {
    const item = pendingDelete.value;
    pendingDelete.value = null;

    if (item) {
        await act(item.id, () => backups.remove(item.id));
    }
}

function askScheduleDelete(schedule: BackupSchedule): void {
    deleteScheduleBackups.value = false;
    pendingScheduleDelete.value = schedule;
}

async function confirmScheduleDelete(): Promise<void> {
    const schedule = pendingScheduleDelete.value;
    pendingScheduleDelete.value = null;

    if (schedule) {
        await act(`s${schedule.id}`, () => backups.removeSchedule(schedule, deleteScheduleBackups.value));
    }
}

onMounted(refresh);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="backups-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <HardDrive class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="text-[13px] font-semibold">Backups</h1>
                <p class="truncate text-[11px] text-fg-muted">Backups are written and restored on the server, in the background. Right-click a database in the explorer and choose “Backup…”.</p>
            </div>
            <button
                type="button"
                class="ml-auto flex h-7 shrink-0 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-40"
                :disabled="refreshing"
                @click="refresh"
            >
                <RefreshCw class="size-3.5" :class="refreshing ? 'animate-spin' : ''" /> Refresh
            </button>
        </header>

        <p v-if="backups.error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ backups.error }}
        </p>
        <p
            v-if="backups.loaded && backups.worker.status === 'offline' && backups.pending + backups.restoresPending > 0"
            class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted"
            role="status"
        >
            No worker is running: backups and restores wait until one is started on the server. How to start it: docs/phase-9b-backup-restore.md.
        </p>

        <div class="min-h-0 flex-1 overflow-auto">
            <section>
                <h2 class="sticky top-0 z-10 border-b border-line bg-surface px-3 py-1 text-[11.5px] font-semibold tracking-wide text-fg-muted uppercase">Backups</h2>
                <div v-if="backups.items.length === 0" class="flex flex-col items-center gap-2 px-6 py-10 text-center text-[12.5px] text-fg-muted">
                    <template v-if="backups.loaded">
                        <HardDrive class="size-8 text-fg-subtle" :stroke-width="1.25" />
                        <p>No backups yet. Right-click a database in the explorer and choose “Backup…”.</p>
                    </template>
                    <LoaderCircle v-else-if="!backups.error" class="size-4 animate-spin" />
                </div>

                <table v-else class="w-full border-collapse text-left text-[12.5px]">
                    <thead class="bg-surface-2 text-[11.5px] text-fg-muted">
                        <tr>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Database</th>
                            <th class="min-w-52 border-b border-line px-3 py-1.5 font-semibold">Status</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Contents</th>
                            <th class="border-b border-line px-3 py-1.5 text-right font-semibold">Size</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Made</th>
                            <th class="sticky right-0 border-b border-line bg-surface-2 px-3 py-1.5"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in backups.items" :key="item.id" class="group align-top hover:bg-surface-2" :data-backup="item.id" :data-status="item.status">
                            <td class="max-w-64 border-b border-line px-3 py-1.5">
                                <p class="truncate font-medium" :title="item.database">{{ item.database }}</p>
                                <p class="truncate text-[11px] text-fg-muted">{{ item.connectionName }} · {{ engineLabel(item.engine) }}</p>
                            </td>
                            <td class="border-b border-line px-3 py-1.5">
                                <span class="flex items-start gap-1.5" :class="STATUS[item.status]?.class">
                                    <component :is="STATUS[item.status]?.icon" class="mt-0.5 size-3.5 shrink-0" :class="item.status === 'running' ? 'animate-spin' : ''" />
                                    {{ statusLabel(item) }}
                                </span>
                                <p v-if="progress(item)" class="mt-0.5 max-w-lg truncate text-fg-muted">{{ progress(item) }}</p>
                                <p v-if="item.error" class="mt-0.5 max-w-lg break-words whitespace-pre-wrap">{{ item.error }}</p>
                            </td>
                            <td class="max-w-56 border-b border-line px-3 py-1.5">
                                <p class="truncate">{{ scopeLabel(item.tables) }}</p>
                                <p class="truncate text-[11px] text-fg-muted">{{ CONTENT_LABELS[item.content] }} · {{ KINDS[item.kind] }}</p>
                            </td>
                            <td class="border-b border-line px-3 py-1.5 text-right whitespace-nowrap tabular-nums">{{ item.status === 'completed' ? formatBytes(item.bytes) : '' }}</td>
                            <td class="border-b border-line px-3 py-1.5 whitespace-nowrap text-fg-muted" :title="item.expiresAt ? `Kept until ${time(item.expiresAt)}` : undefined">
                                <p>{{ time(item.finishedAt ?? item.createdAt) }}</p>
                                <p class="text-[11px]">by {{ item.createdBy.name }}</p>
                            </td>
                            <td class="sticky right-0 border-b border-line bg-surface px-3 py-1 group-hover:bg-surface-2">
                                <div class="flex justify-end gap-1 text-[12px]">
                                    <template v-if="isPending(item)">
                                        <button
                                            type="button"
                                            class="h-6 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                                            :disabled="busy.has(item.id) || item.cancelRequested"
                                            data-action="cancel"
                                            @click="act(item.id, () => backups.cancel(item.id))"
                                        >
                                            Cancel
                                        </button>
                                    </template>
                                    <template v-else>
                                        <button
                                            v-if="item.status === 'completed' && item.canRestore"
                                            type="button"
                                            class="flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover"
                                            data-action="restore"
                                            @click="backups.openRestore(item)"
                                        >
                                            <ArchiveRestore class="size-3.5" /> Restore…
                                        </button>
                                        <a
                                            v-if="item.status === 'completed' && item.canDownload"
                                            :href="routes.backupDownload(item.id)"
                                            class="flex h-6 items-center gap-1 rounded bg-accent px-2 font-medium text-accent-fg hover:opacity-90"
                                            data-action="download"
                                        >
                                            <Download class="size-3.5" /> Download
                                        </a>
                                        <button
                                            v-if="item.canDelete"
                                            type="button"
                                            class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40"
                                            :disabled="busy.has(item.id)"
                                            title="Delete the backup file and this entry"
                                            :aria-label="`Delete the backup of ${item.database}`"
                                            data-action="delete"
                                            @click="pendingDelete = item"
                                        >
                                            <Trash2 class="size-3.5" />
                                        </button>
                                    </template>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section v-if="recentRestores.length > 0">
                <h2 class="sticky top-0 z-10 border-y border-line bg-surface px-3 py-1 text-[11.5px] font-semibold tracking-wide text-fg-muted uppercase">Restores</h2>
                <table class="w-full border-collapse text-left text-[12.5px]">
                    <tbody>
                        <tr v-for="item in recentRestores" :key="item.id" class="group align-top hover:bg-surface-2" :data-restore="item.id" :data-status="item.status">
                            <td class="max-w-64 border-b border-line px-3 py-1.5">
                                <p class="truncate font-medium">{{ item.backup.database }} → {{ item.targetDatabase }}</p>
                                <p class="truncate text-[11px] text-fg-muted">{{ item.connectionName }} · {{ item.mode === 'original' ? 'Over the original database' : 'As a new database' }}</p>
                            </td>
                            <td class="min-w-52 border-b border-line px-3 py-1.5">
                                <span class="flex items-start gap-1.5" :class="STATUS[item.status]?.class">
                                    <component :is="STATUS[item.status]?.icon" class="mt-0.5 size-3.5 shrink-0" :class="item.status === 'running' ? 'animate-spin' : ''" />
                                    {{ statusLabel(item) }}
                                </span>
                                <p v-if="progress(item)" class="mt-0.5 max-w-lg truncate text-fg-muted">{{ progress(item) }}</p>
                                <p v-if="item.error" class="mt-0.5 max-w-lg break-words whitespace-pre-wrap">{{ item.error }}</p>
                                <ul v-if="item.warnings.length > 0" class="mt-0.5 max-w-lg space-y-0.5">
                                    <li v-for="(warning, index) in item.warnings" :key="index" class="flex gap-1.5 text-warning">
                                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0" /> <span class="min-w-0 break-words">{{ warning }}</span>
                                    </li>
                                </ul>
                            </td>
                            <td class="border-b border-line px-3 py-1.5 whitespace-nowrap text-fg-muted">{{ time(item.finishedAt ?? item.createdAt) }}</td>
                            <td class="border-b border-line px-3 py-1 text-right">
                                <button
                                    v-if="isPending(item)"
                                    type="button"
                                    class="h-6 rounded border border-line px-2 text-[12px] hover:bg-hover disabled:opacity-40"
                                    :disabled="busy.has(item.id) || item.cancelRequested"
                                    data-action="cancel-restore"
                                    @click="act(item.id, () => backups.cancelRestore(item.id))"
                                >
                                    Cancel
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section>
                <div class="sticky top-0 z-10 flex items-center gap-2 border-y border-line bg-surface px-3 py-1">
                    <h2 class="text-[11.5px] font-semibold tracking-wide text-fg-muted uppercase">Schedules</h2>
                    <button
                        type="button"
                        class="ml-auto flex h-6 items-center gap-1 rounded border border-line px-2 text-[12px] hover:bg-hover disabled:opacity-40"
                        :disabled="scheduleTarget === null"
                        :title="scheduleTarget ? `A schedule for ${scheduleTarget.database}` : 'Select a database of an open connection you own in the explorer first'"
                        data-action="new-schedule"
                        @click="scheduleTarget && backups.openSchedule({ ...scheduleTarget, schedule: null })"
                    >
                        <Plus class="size-3.5" /> New schedule
                    </button>
                </div>
                <p v-if="backups.schedulesError" class="px-3 py-1.5 text-[12px] text-danger" role="alert">{{ backups.schedulesError }}</p>
                <p v-else-if="backups.schedules.length === 0" class="flex items-center gap-2 px-3 py-3 text-[12.5px] text-fg-muted">
                    <CalendarClock class="size-4 text-fg-subtle" /> No schedules. Back up a database every day or week, and keep the last few.
                </p>
                <table v-else class="w-full border-collapse text-left text-[12.5px]">
                    <tbody>
                        <tr v-for="schedule in backups.schedules" :key="schedule.id" class="group align-top hover:bg-surface-2" :data-schedule="schedule.id">
                            <td class="max-w-64 border-b border-line px-3 py-1.5">
                                <p class="truncate font-medium">{{ schedule.database }}</p>
                                <p class="truncate text-[11px] text-fg-muted">{{ connectionName(schedule.connectionId) }} · {{ scopeLabel(schedule.tables) }} · {{ CONTENT_LABELS[schedule.content] }}</p>
                            </td>
                            <td class="border-b border-line px-3 py-1.5">
                                <p :class="schedule.enabled ? '' : 'text-fg-muted'">{{ when(schedule) }}{{ schedule.enabled ? '' : ' (paused)' }}</p>
                                <p class="text-[11px] text-fg-muted">{{ retention(schedule) }}</p>
                            </td>
                            <td class="border-b border-line px-3 py-1.5 text-fg-muted">
                                <p v-if="schedule.enabled && schedule.nextRunAt">Next: {{ time(schedule.nextRunAt) }}</p>
                                <p v-if="schedule.lastRunAt || schedule.lastStatus" class="text-[11px]">Last: {{ schedule.lastStatus ?? '' }} {{ time(schedule.lastRunAt) }}</p>
                            </td>
                            <td class="border-b border-line px-3 py-1">
                                <div class="flex justify-end gap-1 text-[12px]">
                                    <button
                                        type="button"
                                        class="grid size-6 place-items-center rounded border border-line hover:bg-hover"
                                        title="Edit"
                                        :aria-label="`Edit the schedule of ${schedule.database}`"
                                        data-action="edit"
                                        @click="backups.openSchedule({ connectionId: schedule.connectionId, database: schedule.database, schema: null, schedule })"
                                    >
                                        <Pencil class="size-3.5" />
                                    </button>
                                    <button
                                        type="button"
                                        class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40"
                                        :title="schedule.enabled ? 'Pause' : 'Resume'"
                                        :aria-label="schedule.enabled ? 'Pause' : 'Resume'"
                                        :disabled="busy.has(`s${schedule.id}`)"
                                        :data-action="schedule.enabled ? 'pause' : 'resume'"
                                        @click="act(`s${schedule.id}`, () => backups.setScheduleEnabled(schedule, !schedule.enabled))"
                                    >
                                        <component :is="schedule.enabled ? Pause : Play" class="size-3.5" />
                                    </button>
                                    <button
                                        type="button"
                                        class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40"
                                        title="Delete the schedule"
                                        :aria-label="`Delete the schedule of ${schedule.database}`"
                                        :disabled="busy.has(`s${schedule.id}`)"
                                        data-action="delete"
                                        @click="askScheduleDelete(schedule)"
                                    >
                                        <Trash2 class="size-3.5" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <div v-if="pendingDelete" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="pendingDelete = null" @mousedown.self="pendingDelete = null">
            <div role="alertdialog" aria-modal="true" aria-labelledby="delete-backup-title" class="w-full max-w-[420px] rounded-md border border-line-strong bg-surface-2 p-4 shadow-2xl">
                <div class="flex gap-3">
                    <TriangleAlert class="size-5 shrink-0 text-danger" />
                    <div class="space-y-1.5 text-[12.5px]">
                        <h2 id="delete-backup-title" class="text-[13px] font-semibold">Delete backup?</h2>
                        <p class="text-fg-muted">
                            The backup of <strong class="text-fg">{{ pendingDelete.database }}</strong> made {{ time(pendingDelete.finishedAt ?? pendingDelete.createdAt) }} is deleted from the
                            server. It cannot be restored afterwards. The database itself is not affected.
                        </p>
                    </div>
                </div>
                <div class="mt-4 flex justify-end gap-2 text-[12.5px]">
                    <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="pendingDelete = null">Cancel</button>
                    <button type="button" class="h-7 rounded bg-danger px-3 font-medium text-white hover:opacity-90" data-testid="confirm-delete-backup" @click="confirmDelete">Delete</button>
                </div>
            </div>
        </div>

        <div v-if="pendingScheduleDelete" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="pendingScheduleDelete = null" @mousedown.self="pendingScheduleDelete = null">
            <div role="alertdialog" aria-modal="true" aria-labelledby="delete-schedule-title" class="w-full max-w-[440px] rounded-md border border-line-strong bg-surface-2 p-4 shadow-2xl">
                <div class="flex gap-3">
                    <TriangleAlert class="size-5 shrink-0 text-danger" />
                    <div class="space-y-1.5 text-[12.5px]">
                        <h2 id="delete-schedule-title" class="text-[13px] font-semibold">Delete schedule?</h2>
                        <p class="text-fg-muted">The schedule of <strong class="text-fg">{{ pendingScheduleDelete.database }}</strong> stops. Its backups are kept for a while unless you delete them too.</p>
                        <label class="flex items-center gap-2">
                            <input v-model="deleteScheduleBackups" type="checkbox" class="accent-accent" data-testid="delete-schedule-and-backups" /> Also delete the backups it made
                        </label>
                    </div>
                </div>
                <div class="mt-4 flex justify-end gap-2 text-[12.5px]">
                    <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="pendingScheduleDelete = null">Cancel</button>
                    <button type="button" class="h-7 rounded bg-danger px-3 font-medium text-white hover:opacity-90" data-testid="confirm-delete-schedule" @click="confirmScheduleDelete">Delete</button>
                </div>
            </div>
        </div>
    </div>
</template>
