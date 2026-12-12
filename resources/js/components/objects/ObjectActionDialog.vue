<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ObjectAction, ObjectLocation } from '@/types/objects';
import { TYPE_LABELS } from '@/utils/explorerNodes';

/**
 * Rename, drop, enable / disable (PostgreSQL triggers) or refresh (materialized views)
 * an object from the explorer. The SQL is a server dry run of the same request; drop
 * needs the name typed exactly. Refusals (e.g. other objects depend on it) are shown
 * as the server words them.
 */
const props = defineProps<{ action: ObjectAction; location: ObjectLocation }>();

const emit = defineEmits<{ close: [] }>();

const workspace = useWorkspaceStore();
const layout = useLayoutStore();
const messages = useMessagesStore();

const name = computed(() => props.location.name ?? '');
const newName = ref(name.value);
const confirmName = ref('');
const sql = ref<string[] | null>(null);
const warnings = ref<string[]>([]);
const previewError = ref<string | null>(null);
const error = ref<string | null>(null);
const running = ref(false);

const kindLabel = computed(() => TYPE_LABELS[props.location.kind]);
const qualified = computed(() => (props.location.schema ? `${props.location.schema}.${name.value}` : name.value));
const title = computed(
    () =>
        ({
            rename: `Rename ${kindLabel.value}`,
            drop: `Drop ${kindLabel.value}`,
            enable: 'Enable Trigger',
            disable: 'Disable Trigger',
            refresh: 'Refresh Materialized View',
        })[props.action],
);
const confirmLabel = computed(() => ({ rename: 'Rename', drop: `Drop ${kindLabel.value}`, enable: 'Enable', disable: 'Disable', refresh: 'Refresh' })[props.action]);
const ready = computed(() => {
    switch (props.action) {
        case 'rename':
            return newName.value.trim() !== '' && newName.value !== name.value;
        case 'drop':
            return confirmName.value === name.value;
        default:
            return true;
    }
});

function options(dryRun: boolean): { newName?: string; confirmName?: string; dryRun: boolean } {
    switch (props.action) {
        case 'rename':
            return { newName: newName.value, dryRun };
        case 'drop':
            return dryRun ? { dryRun } : { confirmName: confirmName.value, dryRun };
        default:
            return { dryRun };
    }
}

let previewSequence = 0;

async function preview(): Promise<void> {
    if (props.action === 'rename' && !ready.value) {
        sql.value = null;

        return;
    }

    const sequence = ++previewSequence;
    previewError.value = null;

    try {
        const plan = await objectApi.action(props.location, props.action, options(true));

        if (sequence === previewSequence && 'statements' in plan) {
            sql.value = plan.statements;
            warnings.value = plan.warnings.map((warning) => warning.message);
        }
    } catch (caught) {
        if (sequence === previewSequence) {
            sql.value = null;
            previewError.value = caught instanceof ApiError ? caught.message : 'Could not prepare the SQL.';
        }
    }
}

onMounted(preview);
watch(newName, () => void preview());

/** Tabs showing the object (editor; for views also data and structure): closed when it is dropped or renamed. */
function closeObjectTabs(): void {
    const { connectionId, database, schema, kind } = props.location;
    const isView = kind === 'view' || kind === 'materialized_view';

    workspace.tabs
        .filter(
            (tab) =>
                tab.params.connectionId === connectionId &&
                tab.params.database === database &&
                (tab.params.schema ?? null) === schema &&
                ((tab.kind === 'definition' &&
                    tab.params.objectType === kind &&
                    tab.params.lookupName === props.location.lookupName &&
                    // PostgreSQL: triggers on different tables may share a name.
                    (kind !== 'trigger' || tab.params.table === props.location.table)) ||
                    (isView && (tab.kind === 'data' || tab.kind === 'structure') && tab.params.table === name.value)),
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
        await objectApi.action(props.location, props.action, options(false));
        layout.requestExplorerReload(props.location.connectionId, props.location.database, props.location.schema, props.location.kind);

        if (props.action === 'rename' || props.action === 'drop') {
            closeObjectTabs();
        }

        messages.push(
            'success',
            {
                rename: `Renamed “${qualified.value}” to “${newName.value}”.`,
                drop: `Dropped “${qualified.value}”.`,
                enable: `Enabled “${qualified.value}”.`,
                disable: `Disabled “${qualified.value}”.`,
                refresh: `Refreshed “${qualified.value}”.`,
            }[props.action],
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
            aria-labelledby="object-action-title"
            class="flex max-h-[85vh] w-full max-w-[560px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="object-action-dialog"
            @submit.prevent="run"
        >
            <div class="border-b border-line px-4 py-3">
                <h2 id="object-action-title" class="text-[13px] font-semibold">{{ title }}</h2>
                <p class="mt-0.5 truncate text-[12px] text-fg-muted">
                    {{ location.database }} · {{ qualified }}<template v-if="location.table"> on {{ location.table }}</template>
                </p>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <label v-if="action === 'rename'" class="flex flex-col gap-1">
                    <span class="text-fg-muted">New name</span>
                    <input v-model="newName" class="h-7 rounded border border-line bg-surface px-2" data-testid="action-new-name" autofocus />
                </label>

                <template v-if="action === 'drop'">
                    <p class="flex gap-2 text-danger">
                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                        <span>The {{ kindLabel.toLowerCase() }} “{{ qualified }}” will be deleted. This cannot be undone.</span>
                    </p>
                    <label class="flex flex-col gap-1">
                        <span class="text-fg-muted">Type <strong class="font-mono text-fg">{{ name }}</strong> to confirm</span>
                        <input
                            v-model="confirmName"
                            class="h-7 rounded border border-line bg-surface px-2 font-mono"
                            data-testid="action-confirm-name"
                            autocomplete="off"
                            spellcheck="false"
                        />
                    </label>
                </template>

                <ul v-if="warnings.length > 0" class="space-y-1 text-fg-muted">
                    <li v-for="(warning, index) in warnings" :key="index" class="flex gap-2">
                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                        <span>{{ warning }}</span>
                    </li>
                </ul>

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
                    :class="action === 'drop' ? 'bg-danger text-white' : 'bg-accent text-accent-fg'"
                    :disabled="!ready || running"
                    data-testid="action-confirm"
                >
                    <LoaderCircle v-if="running" class="size-3.5 animate-spin" />
                    {{ confirmLabel }}
                </button>
            </div>
        </form>
    </div>
</template>
