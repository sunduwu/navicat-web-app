<script setup lang="ts">
import { HardDrive, LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import TableChecklist from '@/components/export/TableChecklist.vue';
import { ApiError } from '@/services/http';
import { useBackupsStore } from '@/stores/backups';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';
import type { BackupContent, BackupTarget } from '@/types/backups';
import { CONTENT_LABELS } from '@/utils/backups';

/** A backup of one database (Phase 9B): all of it or chosen tables, kept on the server. */
const props = defineProps<{ target: BackupTarget }>();
const emit = defineEmits<{ close: [] }>();

const backups = useBackupsStore();
const workspace = useWorkspaceStore();
const profile = computed(() => useConnectionsStore().byId(props.target.connectionId));
const connectionName = computed(() => profile.value?.name ?? '');
/** Tables are chosen within one schema: right-click the schema for that. */
const tablesBlocked = computed(() => (profile.value?.supportsSchemas && props.target.schema === null ? 'To choose tables, right-click their schema in the explorer.' : null));

const scope = ref<'whole' | 'tables'>('whole');
const tables = ref<string[]>([]);
const content = ref<BackupContent>('both');
const starting = ref(false);
const error = ref<string | null>(null);

const problem = computed(() => (scope.value === 'tables' && tables.value.length === 0 ? 'Choose at least one table.' : null));

async function start(): Promise<void> {
    if (starting.value || problem.value) {
        return;
    }

    starting.value = true;
    error.value = null;

    try {
        await backups.start(props.target.connectionId, {
            database: props.target.database,
            tables: scope.value === 'tables' ? tables.value.map((name) => ({ schema: props.target.schema, name })) : [],
            content: content.value,
        });
        workspace.open('backups');
        emit('close');
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = Object.values(apiError?.fieldErrors ?? {})[0]?.[0] ?? apiError?.message ?? 'The backup could not be started.';
    } finally {
        starting.value = false;
    }
}

onMounted(() => void backups.refresh());
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!starting && emit('close')" @mousedown.self="!starting && emit('close')">
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="backup-title"
            class="flex max-h-[85vh] w-full max-w-[520px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="backup-dialog"
            novalidate
            @submit.prevent="start"
        >
            <div class="flex items-start gap-2 border-b border-line px-4 py-3">
                <HardDrive class="mt-0.5 size-4 shrink-0 text-fg-muted" />
                <div class="min-w-0">
                    <h2 id="backup-title" class="truncate text-[13px] font-semibold">Back up “{{ target.database }}”</h2>
                    <p class="mt-0.5 truncate text-[12px] text-fg-muted">{{ [connectionName, target.database, target.schema].filter(Boolean).join(' · ') }}</p>
                </div>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <fieldset>
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">What</legend>
                    <label class="flex items-center gap-2 py-0.5"><input v-model="scope" type="radio" value="whole" data-scope="whole" class="accent-accent" /> Whole database</label>
                    <label class="flex items-center gap-2 py-0.5" :class="tablesBlocked ? 'text-fg-subtle' : ''" :title="tablesBlocked ?? undefined"><input v-model="scope" type="radio" value="tables" :disabled="tablesBlocked !== null" data-scope="tables" class="accent-accent" /> Chosen tables</label>
                    <p v-if="scope === 'whole'" class="mt-1 text-[11.5px] text-fg-muted">Tables, views, routines, triggers and events, where the engine has them.</p>
                </fieldset>

                <TableChecklist v-if="scope === 'tables'" v-model="tables" tables-only :connection-id="target.connectionId" :database="target.database" :schema="target.schema" />

                <fieldset>
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Content</legend>
                    <label v-for="(label, value) in CONTENT_LABELS" :key="value" class="flex items-center gap-2 py-0.5">
                        <input v-model="content" type="radio" :value="value" :data-content="value" class="accent-accent" /> {{ label }}
                    </label>
                </fieldset>

                <p class="text-[11.5px] text-fg-muted">The backup is written on the server and kept there, with its history in the Backups tab. You can keep working, or close the page.</p>
                <p v-if="backups.loaded && backups.worker.status === 'offline'" class="flex gap-2 text-fg-muted">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <span>No worker is running on the server. The backup waits until one is started.</span>
                </p>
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
                    class="flex h-7 items-center gap-1.5 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    :disabled="starting || problem !== null"
                    data-testid="start-backup"
                >
                    <LoaderCircle v-if="starting" class="size-3.5 animate-spin" /> Start backup
                </button>
            </div>
        </form>
    </div>
</template>
