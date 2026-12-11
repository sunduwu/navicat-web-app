<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { TableActionKind, TableActionRequest } from '@/types/schema';

/**
 * Rename, truncate or drop a table from the explorer. The SQL is a server dry run of the
 * same request; drop needs the table name typed exactly. The server refuses a drop or
 * truncate of a table other tables reference (its message is shown as is).
 */
const props = defineProps<{
    action: TableActionKind;
    location: { connectionId: number; database: string; schema: string | null; table: string };
    /** Connection engine type (cascade is offered on PostgreSQL only). */
    engine: string;
}>();

const emit = defineEmits<{ close: [] }>();

const workspace = useWorkspaceStore();
const layout = useLayoutStore();
const messages = useMessagesStore();

const newName = ref(props.location.table);
const cascade = ref(false);
const confirmName = ref('');
const sql = ref<string[] | null>(null);
const previewError = ref<string | null>(null);
const error = ref<string | null>(null);
const running = ref(false);

const supportsCascade = computed(() => props.engine === 'pgsql');
const qualified = computed(() => (props.location.schema ? `${props.location.schema}.${props.location.table}` : props.location.table));
const title = computed(() => ({ rename: 'Rename Table', truncate: 'Truncate Table', drop: 'Drop Table' })[props.action]);
const ready = computed(() => {
    switch (props.action) {
        case 'rename':
            return newName.value.trim() !== '' && newName.value !== props.location.table;
        case 'drop':
            return confirmName.value === props.location.table;
        default:
            return true;
    }
});

function request(): TableActionRequest {
    const base = { database: props.location.database, schema: props.location.schema, table: props.location.table, action: props.action };

    switch (props.action) {
        case 'rename':
            return { ...base, newName: newName.value };
        case 'truncate':
            return { ...base, cascade: cascade.value };
        default:
            return { ...base, confirmName: confirmName.value };
    }
}

let previewSequence = 0;

async function preview(): Promise<void> {
    if (props.action === 'rename' && !ready.value) {
        sql.value = null;

        return;
    }

    const sequence = ++previewSequence;
    const { confirmName: _, ...dryRun } = request();
    previewError.value = null;

    try {
        const plan = await schemaApi.previewAction(props.location.connectionId, dryRun);

        if (sequence === previewSequence) {
            sql.value = plan.statements;
        }
    } catch (caught) {
        if (sequence === previewSequence) {
            sql.value = null;
            previewError.value = caught instanceof ApiError ? caught.message : 'Could not prepare the SQL.';
        }
    }
}

onMounted(preview);
watch([newName, cascade], () => void preview());

/** Tabs showing the table (structure, data): closed when it is dropped or renamed. */
function closeTableTabs(): void {
    const { connectionId, database, schema, table } = props.location;

    workspace.tabs
        .filter(
            (tab) =>
                tab.params.connectionId === connectionId &&
                tab.params.database === database &&
                (tab.params.schema ?? null) === schema &&
                tab.params.table === table,
        )
        .map((tab) => tab.id)
        .forEach((id) => workspace.close(id, true));
}

async function run(): Promise<void> {
    if (!ready.value || running.value) {
        return;
    }

    running.value = true;
    error.value = null;

    try {
        await schemaApi.action(props.location.connectionId, request());
        layout.requestExplorerReload(props.location.connectionId, props.location.database, props.location.schema);

        if (props.action !== 'truncate') {
            closeTableTabs();
        }

        messages.push(
            'success',
            props.action === 'rename'
                ? `Renamed “${qualified.value}” to “${newName.value}”.`
                : props.action === 'drop'
                  ? `Dropped “${qualified.value}”.`
                  : `Truncated “${qualified.value}”.`,
        );
        emit('close');
    } catch (caught) {
        error.value = caught instanceof ApiError ? caught.message : 'The request failed.';
    } finally {
        running.value = false;
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!running && emit('close')" @mousedown.self="!running && emit('close')">
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="table-action-title"
            class="flex max-h-[85vh] w-full max-w-[560px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="table-action-dialog"
            @submit.prevent="run"
        >
            <div class="border-b border-line px-4 py-3">
                <h2 id="table-action-title" class="text-[13px] font-semibold">{{ title }}</h2>
                <p class="mt-0.5 truncate text-[12px] text-fg-muted">{{ location.database }} · {{ qualified }}</p>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <label v-if="action === 'rename'" class="flex flex-col gap-1">
                    <span class="text-fg-muted">New name</span>
                    <input v-model="newName" class="h-7 rounded border border-line bg-surface px-2" data-testid="action-new-name" autofocus />
                </label>

                <template v-if="action !== 'rename'">
                    <p class="flex gap-2 text-danger">
                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                        <span v-if="action === 'drop'">The table “{{ qualified }}” and all its rows will be deleted. This cannot be undone.</span>
                        <span v-else>All rows of “{{ qualified }}” will be deleted. This cannot be undone.</span>
                    </p>
                    <label v-if="action === 'truncate' && supportsCascade" class="flex items-center gap-1.5">
                        <input v-model="cascade" type="checkbox" data-testid="action-cascade" />
                        Also truncate the tables that reference it (CASCADE)
                    </label>
                    <label v-if="action === 'drop'" class="flex flex-col gap-1">
                        <span class="text-fg-muted">Type <strong class="font-mono text-fg">{{ location.table }}</strong> to confirm</span>
                        <input
                            v-model="confirmName"
                            class="h-7 rounded border border-line bg-surface px-2 font-mono"
                            data-testid="action-confirm-name"
                            autocomplete="off"
                            spellcheck="false"
                        />
                    </label>
                </template>

                <div>
                    <p class="mb-1 text-[11.5px] font-semibold text-fg-muted">SQL</p>
                    <pre
                        v-if="sql"
                        class="rounded border border-line bg-surface px-3 py-2 font-mono text-[12px] whitespace-pre-wrap"
                        data-testid="action-sql"
                    >{{ sql.map((statement) => `${statement};`).join('\n') }}</pre>
                    <p v-else-if="previewError" class="text-fg-muted">{{ previewError }}</p>
                    <p v-else-if="action === 'rename'" class="text-fg-muted">Enter a new name to see the SQL.</p>
                    <p v-else class="flex items-center gap-1.5 text-fg-muted"><LoaderCircle class="size-3.5 animate-spin" /> Preparing…</p>
                </div>

                <p v-if="error" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span>{{ error }}</span>
                </p>
            </div>

            <div class="flex justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="running" @click="emit('close')">Cancel</button>
                <button
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded px-3 font-medium hover:opacity-90 disabled:opacity-50"
                    :class="action === 'rename' ? 'bg-accent text-accent-fg' : 'bg-danger text-white'"
                    :disabled="!ready || running"
                    data-testid="action-confirm"
                >
                    <LoaderCircle v-if="running" class="size-3.5 animate-spin" />
                    {{ action === 'rename' ? 'Rename' : action === 'drop' ? 'Drop Table' : 'Truncate' }}
                </button>
            </div>
        </form>
    </div>
</template>
