<script setup lang="ts">
import { LoaderCircle, Plug, SquarePlus, TriangleAlert } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import TableDesigner from '@/components/designer/TableDesigner.vue';
import { newTableParams, useObjectTabs } from '@/composables/useObjectTabs';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { TableLocation } from '@/types/data';
import type { SchemaEditorInfo } from '@/types/schema';
import type { WorkspaceTab } from '@/types/workspace';

const props = defineProps<{ tab: WorkspaceTab }>();

const store = useConnectionsStore();
const workspace = useWorkspaceStore();
const layout = useLayoutStore();
const { openStructure } = useObjectTabs();

const params = computed(() => newTableParams(props.tab.params));
const profile = computed(() => (params.value ? store.byId(params.value.connectionId) : undefined));
const info = ref<SchemaEditorInfo | null>(null);
const error = ref<{ code: string; message: string } | null>(null);

async function load(): Promise<void> {
    const location = params.value;

    if (!location || !profile.value) {
        error.value = { code: 'invalid_tab', message: 'This tab no longer points to a valid database. Close it and start again from the explorer.' };

        return;
    }

    error.value = null;

    try {
        info.value = await schemaApi.editorInfo(location.connectionId, { database: location.database, schema: location.schema });
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'Could not open the table designer.' };

        if (apiError?.code === 'not_connected') {
            await store.refreshOne(location.connectionId);
        }
    }
}

async function connect(): Promise<void> {
    if (profile.value && (await store.connect(profile.value.id))) {
        await load();
    }
}

useLoadWhenActive(() => props.tab, load);

watch(
    () => profile.value?.state.status,
    (status) => {
        if (status === 'connected' && error.value?.code === 'not_connected') {
            void load();
        }
    },
);

function saved(location: TableLocation): void {
    const current = params.value;

    if (!current) {
        return;
    }

    layout.requestExplorerReload(current.connectionId, location.database, location.schema);
    workspace.close(props.tab.id, true);
    openStructure({ connectionId: current.connectionId, database: location.database, schema: location.schema, object: location.table, objectKind: 'table' });
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="new-table-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-4 py-2.5">
            <SquarePlus class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="truncate text-[13.5px] font-semibold">New table</h1>
                <p class="truncate text-[11.5px] text-fg-muted">
                    <template v-if="profile">{{ profile.name }}</template>
                    <template v-if="params"> · {{ params.database }}<template v-if="params.schema">.{{ params.schema }}</template></template>
                </p>
            </div>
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

        <div v-else-if="!info || !params" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
            <LoaderCircle class="size-4 animate-spin" /> Loading…
        </div>

        <TableDesigner
            v-else
            :tab-id="tab.id"
            :connection-id="params.connectionId"
            :location="{ database: params.database, schema: params.schema, table: null }"
            :definition="null"
            :version="null"
            :info="info"
            @saved="saved"
            @reload="load"
        />
    </div>
</template>
