<script setup lang="ts">
import { Eye, KeyRound, Link2, LoaderCircle, Plug, RefreshCw, Rows3, Table2, TriangleAlert } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import TableDesigner from '@/components/designer/TableDesigner.vue';
import { structureParams, useObjectTabs } from '@/composables/useObjectTabs';
import { useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { TableLocation } from '@/types/data';
import type { TableStructure } from '@/types/explorer';
import type { TableDefinitionRead } from '@/types/schema';
import type { WorkspaceTab } from '@/types/workspace';
import { closedFeatureHint } from '@/utils/engines';

const props = defineProps<{ tab: WorkspaceTab }>();

type Section = 'columns' | 'indexes' | 'foreignKeys';

const store = useConnectionsStore();
const workspace = useWorkspaceStore();
const layout = useLayoutStore();
const { openStructure, openData } = useObjectTabs();

const params = computed(() => structureParams(props.tab.params));
const profile = computed(() => (params.value ? store.byId(params.value.connectionId) : undefined));
// Phase 9A: what this user may do on this connection (a read share never designs).
const connectionPermissions = useConnectionPermissions(() => params.value?.connectionId);

const structure = ref<TableStructure | null>(null);
/** Engines without a designer (Oracle, core only) show the read-only structure instead. */
const designerClosed = computed(() =>
    connectionPermissions.can('schema.modify') && params.value?.objectKind === 'table' ? closedFeatureHint(profile.value?.type, 'designer') : null,
);
/** Tables of users who may change the schema open in the table designer. */
const canDesign = computed(() => connectionPermissions.can('schema.modify') && params.value?.objectKind === 'table' && designerClosed.value === null);
const design = ref<TableDefinitionRead | null>(null);
// Exposed refs are unwrapped on the component instance: `dirty` is a plain boolean here.
const designer = ref<{ dirty: boolean } | null>(null);
const loading = ref(false);
const error = ref<{ code: string; message: string } | null>(null);
const section = ref<Section>('columns');

const isView = computed(() => params.value?.objectKind === 'view' || params.value?.objectKind === 'materialized_view');
const kindLabel = computed(() => {
    switch (params.value?.objectKind) {
        case 'view':
            return 'View';
        case 'materialized_view':
            return 'Materialized view';
        default:
            return 'Table';
    }
});

const sections = computed<{ id: Section; label: string; count: number }[]>(() => [
    { id: 'columns', label: 'Columns', count: structure.value?.columns.length ?? 0 },
    { id: 'indexes', label: 'Indexes', count: structure.value?.indexes.length ?? 0 },
    { id: 'foreignKeys', label: 'Foreign Keys', count: structure.value?.foreignKeys.length ?? 0 },
]);

async function load(refresh = false): Promise<void> {
    const location = params.value;

    if (!location) {
        error.value = { code: 'invalid_tab', message: 'This tab no longer points to a valid object. Close it and open the object again.' };

        return;
    }

    if (!profile.value) {
        error.value = { code: 'not_found', message: 'The connection of this tab no longer exists.' };

        return;
    }

    loading.value = true;
    error.value = null;

    try {
        if (canDesign.value) {
            design.value = await schemaApi.definition(location.connectionId, { database: location.database, schema: location.schema, table: location.table });
        } else {
            structure.value = await explorerApi.structure(location.connectionId, location.database, location.schema, location.table, refresh);
        }
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'Could not load the structure.' };

        if (apiError?.code === 'not_connected') {
            // The session expired or was closed elsewhere: resync the explorer.
            await store.refreshOne(location.connectionId);
        }
    } finally {
        loading.value = false;
    }
}

function reloadFromServer(): void {
    if (designer.value?.dirty === true && !window.confirm('Reload the table from the server and discard your unsaved structure changes?')) {
        return;
    }

    void load(true);
}

function saved(location: TableLocation): void {
    const current = params.value;

    if (!current) {
        return;
    }

    layout.requestExplorerReload(current.connectionId, location.database, location.schema);

    if (location.table !== current.table) {
        // Renamed: the tab follows the table.
        workspace.close(props.tab.id, true);
        openStructure({ connectionId: current.connectionId, database: location.database, schema: location.schema, object: location.table, objectKind: 'table' });
    } else {
        void load();
    }
}

async function connect(): Promise<void> {
    if (profile.value && (await store.connect(profile.value.id))) {
        await load();
    }
}

useLoadWhenActive(() => props.tab, load);

// Reconnected from the explorer while this tab showed "not connected".
watch(
    () => profile.value?.state.status,
    (status) => {
        if (status === 'connected' && error.value?.code === 'not_connected') {
            void load();
        }
    },
);

function openReferenced(reference: { name: string; schema: string | null; database: string | null }): void {
    const location = params.value;

    if (!location) {
        return;
    }

    openStructure({
        connectionId: location.connectionId,
        database: reference.database ?? location.database,
        schema: reference.schema ?? location.schema,
        object: reference.name,
        objectKind: 'table',
    });
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="structure-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-4 py-2.5">
            <component :is="isView ? Eye : Table2" class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="truncate text-[13.5px] font-semibold">
                    {{ params?.schema ? `${params.schema}.` : '' }}{{ params?.table ?? tab.title }}
                </h1>
                <p class="truncate text-[11.5px] text-fg-muted">
                    {{ kindLabel }}
                    <template v-if="profile"> · {{ profile.name }}</template>
                    <template v-if="params"> · {{ params.database }}</template>
                </p>
            </div>
            <button
                v-if="params"
                type="button"
                class="ml-auto flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover"
                title="Browse and edit the rows"
                @click="openData({ connectionId: params.connectionId, database: params.database, schema: params.schema, object: params.table, objectKind: params.objectKind ?? 'table' })"
            >
                <Rows3 class="size-3.5" /> Open Data
            </button>
            <button
                type="button"
                class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-50"
                :class="params ? '' : 'ml-auto'"
                :disabled="loading"
                title="Reload from the server"
                @click="reloadFromServer"
            >
                <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" /> Refresh
            </button>
        </header>

        <div v-if="error" class="flex flex-col items-center gap-2 px-6 py-10 text-center" role="alert">
            <TriangleAlert class="size-7 text-danger" :stroke-width="1.5" />
            <p class="max-w-md text-[12.5px]">{{ error.message }}</p>
            <button
                v-if="error.code === 'not_connected' && profile"
                type="button"
                class="mt-1 flex h-7 items-center gap-1.5 rounded bg-accent px-3 text-[12px] font-medium text-accent-fg hover:opacity-90"
                :disabled="store.busy[profile.id] !== undefined"
                @click="connect"
            >
                <Plug class="size-3.5" /> Connect to {{ profile.name }}
            </button>
        </div>

        <div v-else-if="canDesign ? !design : !structure" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
            <LoaderCircle class="size-4 animate-spin" /> Loading structure…
        </div>

        <TableDesigner
            v-else-if="canDesign && design && params"
            ref="designer"
            :tab-id="tab.id"
            :connection-id="params.connectionId"
            :location="{ database: params.database, schema: params.schema, table: params.table }"
            :definition="design.definition"
            :version="design.version"
            :info="design.info"
            :referenced-by="design.referencedBy"
            @saved="saved"
            @reload="load(true)"
        />

        <template v-else-if="structure">
            <p v-if="designerClosed" class="shrink-0 border-b border-line px-4 py-1.5 text-[11.5px] text-fg-muted" data-testid="designer-unavailable">{{ designerClosed }}</p>
            <nav class="flex shrink-0 gap-0.5 border-b border-line px-3" role="tablist" aria-label="Structure sections">
                <button
                    v-for="item in sections"
                    :key="item.id"
                    type="button"
                    role="tab"
                    :aria-selected="section === item.id"
                    class="-mb-px border-b-2 px-2.5 py-1.5 text-[12px]"
                    :class="section === item.id ? 'border-accent font-medium text-fg' : 'border-transparent text-fg-muted hover:text-fg'"
                    :data-section="item.id"
                    @click="section = item.id"
                >
                    {{ item.label }} <span class="ml-0.5 text-[11px] opacity-60">{{ item.count }}</span>
                </button>
            </nav>

            <div class="min-h-0 flex-1 overflow-auto">
                <table v-if="section === 'columns'" class="w-full border-collapse text-left text-[12.5px]" data-testid="columns-table">
                    <thead class="sticky top-0 z-10 bg-surface-2 text-[11.5px] text-fg-muted">
                        <tr>
                            <th class="w-10 border-b border-line px-3 py-1.5 font-semibold">#</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Name</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Type</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Null</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Default</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Extra</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Collation</th>
                            <th class="border-b border-line px-3 py-1.5 font-semibold">Comment</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="column in structure.columns" :key="column.name" class="hover:bg-surface-2">
                            <td class="border-b border-line px-3 py-1 text-fg-subtle">{{ column.position }}</td>
                            <td class="border-b border-line px-3 py-1 font-medium">
                                <span class="inline-flex items-center gap-1.5">
                                    <KeyRound v-if="column.primaryKey" class="size-3 text-warning" aria-label="Primary key" />
                                    {{ column.name }}
                                </span>
                            </td>
                            <td class="border-b border-line px-3 py-1 font-mono text-[12px] whitespace-nowrap">{{ column.dataType }}</td>
                            <td class="border-b border-line px-3 py-1">{{ column.nullable ? 'YES' : 'NO' }}</td>
                            <td class="border-b border-line px-3 py-1 font-mono text-[12px]">
                                <span v-if="column.default === null" class="text-fg-subtle">—</span>
                                <template v-else>{{ column.default }}</template>
                            </td>
                            <td class="border-b border-line px-3 py-1 whitespace-nowrap text-fg-muted">
                                <template v-if="column.autoIncrement">auto increment</template>
                                <template v-else-if="column.generationExpression">generated: {{ column.generationExpression }}</template>
                            </td>
                            <td class="border-b border-line px-3 py-1 text-fg-muted">{{ column.collation ?? '' }}</td>
                            <td class="border-b border-line px-3 py-1 text-fg-muted">{{ column.comment ?? '' }}</td>
                        </tr>
                    </tbody>
                </table>

                <template v-else-if="section === 'indexes'">
                    <p v-if="structure.indexes.length === 0" class="px-4 py-6 text-center text-[12.5px] text-fg-muted">
                        {{ isView ? 'Views have no indexes.' : 'This table has no indexes.' }}
                    </p>
                    <table v-else class="w-full border-collapse text-left text-[12.5px]" data-testid="indexes-table">
                        <thead class="sticky top-0 z-10 bg-surface-2 text-[11.5px] text-fg-muted">
                            <tr>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Name</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Columns</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Kind</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Method</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Condition</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="index in structure.indexes" :key="index.name" class="hover:bg-surface-2">
                                <td class="border-b border-line px-3 py-1 font-medium">{{ index.name }}</td>
                                <td class="border-b border-line px-3 py-1 font-mono text-[12px]">
                                    {{ index.columns.join(', ') }}<span v-if="index.included?.length" class="text-fg-muted"> INCLUDE ({{ index.included.join(', ') }})</span>
                                </td>
                                <td class="border-b border-line px-3 py-1">{{ index.primary ? 'PRIMARY' : index.unique ? 'UNIQUE' : 'INDEX' }}</td>
                                <td class="border-b border-line px-3 py-1 text-fg-muted">{{ index.method ?? '' }}</td>
                                <td class="border-b border-line px-3 py-1 font-mono text-[12px] text-fg-muted">{{ index.predicate ?? '' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </template>

                <template v-else>
                    <p v-if="structure.foreignKeys.length === 0" class="px-4 py-6 text-center text-[12.5px] text-fg-muted">
                        {{ isView ? 'Views have no foreign keys.' : 'This table has no foreign keys.' }}
                    </p>
                    <table v-else class="w-full border-collapse text-left text-[12.5px]" data-testid="foreign-keys-table">
                        <thead class="sticky top-0 z-10 bg-surface-2 text-[11.5px] text-fg-muted">
                            <tr>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Name</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">Columns</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">References</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">On update</th>
                                <th class="border-b border-line px-3 py-1.5 font-semibold">On delete</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="key in structure.foreignKeys" :key="key.name" class="hover:bg-surface-2">
                                <td class="border-b border-line px-3 py-1 font-medium">{{ key.name }}</td>
                                <td class="border-b border-line px-3 py-1 font-mono text-[12px]">{{ key.columns.join(', ') }}</td>
                                <td class="border-b border-line px-3 py-1">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 text-accent hover:underline"
                                        :title="`Open the structure of ${key.referencedTable.name}`"
                                        @click="openReferenced(key.referencedTable)"
                                    >
                                        <Link2 class="size-3" />
                                        {{ key.referencedTable.schema ? `${key.referencedTable.schema}.` : '' }}{{ key.referencedTable.name }}
                                    </button>
                                    <span class="ml-1 font-mono text-[12px] text-fg-muted">({{ key.referencedColumns.join(', ') }})</span>
                                </td>
                                <td class="border-b border-line px-3 py-1 text-fg-muted">{{ key.onUpdate ?? '' }}</td>
                                <td class="border-b border-line px-3 py-1 text-fg-muted">{{ key.onDelete ?? '' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </template>
            </div>
        </template>
    </div>
</template>
