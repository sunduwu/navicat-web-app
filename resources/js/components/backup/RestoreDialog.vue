<script setup lang="ts">
import { ArchiveRestore, LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { profileCan } from '@/composables/useConnectionPermissions';
import { ApiError } from '@/services/http';
import { useBackupsStore } from '@/stores/backups';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';
import type { DatabaseBackup, RestoreMode } from '@/types/backups';
import { formatBytes } from '@/utils/resultFormat';
import { CONTENT_LABELS, accountPermissions, defaultRestoreName, engineFamily, engineLabel, scopeLabel } from '@/utils/backups';

/**
 * Restoring a backup (Phase 9B): into a new database, or over the database it was made
 * from (after a safety backup, and only once its name is typed).
 */
const props = defineProps<{ backup: DatabaseBackup }>();
const emit = defineEmits<{ close: [] }>();

const backups = useBackupsStore();
const connections = useConnectionsStore();
const workspace = useWorkspaceStore();

const family = engineFamily(props.backup.engine);
/** Connections of the backup's engine family the user may restore into. */
const targets = computed(() =>
    connections.sorted.filter((profile) => engineFamily(profile.type) === family && profileCan(profile, accountPermissions(), 'database.restore')),
);

const sourceId = props.backup.connection?.id ?? null;
const connectionId = ref<number | null>(targets.value.find((profile) => profile.id === sourceId)?.id ?? targets.value[0]?.id ?? null);
const target = computed(() => (connectionId.value === null ? undefined : connections.byId(connectionId.value)));
const sameConnection = computed(() => connectionId.value !== null && connectionId.value === sourceId);

const mode = ref<RestoreMode>('new');
const newName = ref(defaultRestoreName(props.backup.database));
const confirmation = ref('');
const keepOwners = ref(true);
const starting = ref(false);
const error = ref<string | null>(null);

/** Why the original database cannot be replaced, or null. */
const originalBlocked = computed(() => {
    if (!sameConnection.value) {
        return 'Only into the connection the backup was made from.';
    }

    return props.backup.content === 'structure' ? 'A structure-only backup cannot replace a database: restore it as a new database.' : null;
});

/** Why the backup cannot go into a new database, or null: a data-only one has no tables to fill there. */
const newBlocked = computed(() => (props.backup.content === 'data' ? 'A data-only backup goes back into its original database: a new one has no tables to fill.' : null));

watch(
    connectionId,
    () => {
        // Owners and privileges of another server may not exist there.
        keepOwners.value = sameConnection.value;
        if (originalBlocked.value !== null) {
            mode.value = 'new';
        } else if (newBlocked.value !== null) {
            mode.value = 'original';
        }
    },
    { immediate: true },
);

const database = computed(() => (mode.value === 'original' ? props.backup.database : newName.value.trim()));

const warnings = computed(() => {
    const list: string[] = [];
    const type = target.value?.type;

    if (type !== undefined && type !== props.backup.engine) {
        list.push(
            `This backup is from ${engineLabel(props.backup.engine)}; ${target.value?.name} is ${engineLabel(type)}. Most of it restores, but features one has and the other lacks may fail.`,
        );
    }

    if (mode.value === 'original') {
        list.push('A safety backup of the current database is made first; it is your way back.');
        list.push(
            props.backup.content === 'data'
                ? 'The tables in the backup are emptied, then filled from it. Other tables are not touched.'
                : 'Objects in the backup replace those of the same name. Objects created after the backup are left as they are.',
        );
    }

    return list;
});

const problem = computed(() => {
    if (connectionId.value === null) {
        return 'No connection of this engine may be restored into.';
    }
    if (mode.value === 'new' && newBlocked.value !== null) {
        return originalBlocked.value ?? newBlocked.value;
    }
    if (database.value === '') {
        return 'Name the new database.';
    }

    return mode.value === 'original' && confirmation.value !== props.backup.database ? 'Type the database name to confirm.' : null;
});

async function start(): Promise<void> {
    if (starting.value || problem.value || connectionId.value === null) {
        return;
    }

    starting.value = true;
    error.value = null;

    try {
        await backups.restore(props.backup.id, {
            connection: connectionId.value,
            mode: mode.value,
            database: database.value,
            ...(mode.value === 'original' ? { confirmation: confirmation.value } : {}),
            keep_owners: keepOwners.value,
        });
        workspace.open('backups');
        emit('close');
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = Object.values(apiError?.fieldErrors ?? {})[0]?.[0] ?? apiError?.message ?? 'The restore could not be started.';
    } finally {
        starting.value = false;
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!starting && emit('close')" @mousedown.self="!starting && emit('close')">
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="restore-title"
            class="flex max-h-[85vh] w-full max-w-[540px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="restore-dialog"
            novalidate
            @submit.prevent="start"
        >
            <div class="flex items-start gap-2 border-b border-line px-4 py-3">
                <ArchiveRestore class="mt-0.5 size-4 shrink-0 text-fg-muted" />
                <div class="min-w-0">
                    <h2 id="restore-title" class="truncate text-[13px] font-semibold">Restore “{{ backup.database }}”</h2>
                    <p class="mt-0.5 truncate text-[12px] text-fg-muted">
                        {{ [backup.connectionName, engineLabel(backup.engine), CONTENT_LABELS[backup.content], scopeLabel(backup.tables), formatBytes(backup.bytes), new Date(backup.finishedAt ?? backup.createdAt).toLocaleString()].join(' · ') }}
                    </p>
                </div>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <label class="block">
                    <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Into connection</span>
                    <select v-model.number="connectionId" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="connection">
                        <option v-for="profile in targets" :key="profile.id" :value="profile.id">{{ profile.name }}</option>
                    </select>
                </label>

                <fieldset>
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Restore as</legend>
                    <label class="flex items-center gap-2 py-0.5" :class="newBlocked ? 'text-fg-subtle' : ''">
                        <input v-model="mode" type="radio" value="new" data-mode="new" class="accent-accent" :disabled="newBlocked !== null" /> A new database
                    </label>
                    <p v-if="newBlocked" class="ml-6 text-[11.5px] text-fg-muted">{{ newBlocked }}</p>
                    <input v-if="mode === 'new' && !newBlocked" v-model="newName" type="text" class="ml-6 h-7 w-[calc(100%-1.5rem)] rounded border border-line bg-surface px-2" maxlength="64" data-field="database" aria-label="New database name" />
                    <label class="flex items-center gap-2 py-0.5" :class="originalBlocked ? 'text-fg-subtle' : ''">
                        <input v-model="mode" type="radio" value="original" data-mode="original" class="accent-accent" :disabled="originalBlocked !== null" /> The original database, “{{ backup.database }}”
                    </label>
                    <p v-if="originalBlocked" class="ml-6 text-[11.5px] text-fg-muted">{{ originalBlocked }}</p>
                </fieldset>

                <label class="flex items-start gap-2">
                    <input v-model="keepOwners" type="checkbox" class="mt-0.5 accent-accent" data-field="keepOwners" />
                    <span>Keep owners and privileges<span class="block text-[11.5px] text-fg-muted">Off: objects belong to the connection’s user, and grants and definers are left out.</span></span>
                </label>

                <ul v-if="warnings.length > 0" class="space-y-1">
                    <li v-for="(warning, index) in warnings" :key="index" class="flex gap-2 text-warning">
                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0" /> <span class="min-w-0 break-words">{{ warning }}</span>
                    </li>
                </ul>

                <label v-if="mode === 'original'" class="block rounded border border-danger/40 bg-danger/5 p-2">
                    <span class="mb-1 block text-[12px]">Type <strong>{{ backup.database }}</strong> to replace it.</span>
                    <input v-model="confirmation" type="text" class="h-7 w-full rounded border border-line bg-surface px-2" autocomplete="off" spellcheck="false" data-field="confirmation" />
                </label>

                <p v-if="error" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span class="min-w-0 break-words">{{ error }}</span>
                </p>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <span v-if="problem" class="mr-auto text-[11.5px] text-fg-muted">{{ problem }}</span>
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="starting" @click="emit('close')">Cancel</button>
                <button
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded px-3 font-medium text-white hover:opacity-90 disabled:opacity-50"
                    :class="mode === 'original' ? 'bg-danger' : 'bg-accent text-accent-fg'"
                    :disabled="starting || problem !== null"
                    data-testid="start-restore"
                >
                    <LoaderCircle v-if="starting" class="size-3.5 animate-spin" /> Restore
                </button>
            </div>
        </form>
    </div>
</template>
