<script setup lang="ts">
import { FilePlus2, LoaderCircle, Plug, TriangleAlert } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import ObjectEditor from '@/components/objects/ObjectEditor.vue';
import { newObjectParams, useObjectTabs } from '@/composables/useObjectTabs';
import { useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ObjectEditorInfo, ObjectLocation } from '@/types/objects';
import type { WorkspaceTab } from '@/types/workspace';
import { TYPE_LABELS } from '@/utils/explorerNodes';
import { objectTemplate } from '@/utils/objectTemplates';

/** The object editor for a view, routine or trigger that does not exist yet. */
const props = defineProps<{ tab: WorkspaceTab }>();

const store = useConnectionsStore();
const workspace = useWorkspaceStore();
const layout = useLayoutStore();
const { openObjectEditor } = useObjectTabs();

const params = computed(() => newObjectParams(props.tab.params));
const profile = computed(() => (params.value ? store.byId(params.value.connectionId) : undefined));
const location = computed<ObjectLocation | null>(() =>
    params.value ? { connectionId: params.value.connectionId, database: params.value.database, schema: params.value.schema, kind: params.value.kind, name: null, table: params.value.table, lookupName: null } : null,
);
// Phase 9A: the connection's own permissions.
const permissions = useConnectionPermissions(() => params.value?.connectionId).permissions;
const info = ref<ObjectEditorInfo | null>(null);
const template = ref('');
const error = ref<{ code: string; message: string } | null>(null);

const KIND_PLURALS: Record<string, string> = { view: 'views', materialized_view: 'materialized views', procedure: 'procedures', function: 'functions', trigger: 'triggers' };

async function load(): Promise<void> {
    const current = location.value;

    if (!current || !profile.value) {
        error.value = { code: 'invalid_tab', message: 'This tab no longer points to a valid database. Close it and start again from the explorer.' };

        return;
    }

    error.value = null;

    try {
        const read = await objectApi.definition(current);

        if (!read.info.kinds.includes(current.kind)) {
            error.value = { code: 'unsupported_change', message: `This database engine has no ${KIND_PLURALS[current.kind]}.` };

            return;
        }

        template.value = objectTemplate(profile.value.type, current.kind, { database: current.database, schema: current.schema, table: current.table });
        info.value = read.info;
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'Could not open the object editor.' };

        if (apiError?.code === 'not_connected') {
            await store.refreshOne(current.connectionId);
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

function saved(next: ObjectLocation): void {
    layout.requestExplorerReload(next.connectionId, next.database, next.schema, next.kind);
    workspace.close(props.tab.id, true);
    openObjectEditor(next);
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="new-object-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-4 py-2.5">
            <FilePlus2 class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="truncate text-[13.5px] font-semibold">New {{ params ? TYPE_LABELS[params.kind].toLowerCase() : 'object' }}</h1>
                <p class="truncate text-[11.5px] text-fg-muted">
                    <template v-if="profile">{{ profile.name }}</template>
                    <template v-if="params"> · {{ params.database }}<template v-if="params.schema">.{{ params.schema }}</template></template>
                    <template v-if="params?.table"> · on {{ params.table }}</template>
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

        <div v-else-if="!info || !location" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
            <LoaderCircle class="size-4 animate-spin" /> Loading…
        </div>

        <ObjectEditor
            v-else
            :tab-id="tab.id"
            :location="location"
            :engine="profile?.type ?? ''"
            :can-modify="permissions.includes('schema.modify')"
            :can-execute="false"
            :definition="template"
            :version="null"
            :info="info"
            :parameters="null"
            @saved="saved"
            @reload="load"
        />
    </div>
</template>
