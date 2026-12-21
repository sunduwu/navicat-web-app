<script setup lang="ts">
import { Copy, Eye, Layers, Link2, LoaderCircle, Plug, RefreshCw, SquareFunction, SquareTerminal, TriangleAlert, Zap } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';
import ObjectEditor from '@/components/objects/ObjectEditor.vue';
import { definitionLocation, definitionParams, useObjectTabs } from '@/composables/useObjectTabs';
import { useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ObjectLocation, ObjectRead } from '@/types/objects';
import type { WorkspaceTab } from '@/types/workspace';
import { closedFeatureHint } from '@/utils/engines';
import { TYPE_LABELS } from '@/utils/explorerNodes';

/**
 * A view, materialized view, procedure, function or trigger in the object editor
 * (Phase 6B; before, a read-only definition). Users without schema.modify get the
 * same tab read-only.
 */
const props = defineProps<{ tab: WorkspaceTab }>();

const store = useConnectionsStore();
const messages = useMessagesStore();
const workspace = useWorkspaceStore();
const layout = useLayoutStore();
const { openStructure, openObjectEditor } = useObjectTabs();

const params = computed(() => definitionParams(props.tab.params));
const location = computed<ObjectLocation | null>(() => (params.value ? definitionLocation(params.value) : null));
const profile = computed(() => (params.value ? store.byId(params.value.connectionId) : undefined));
// Phase 9A: the connection's own permissions (a read share edits nothing).
const permissions = useConnectionPermissions(() => params.value?.connectionId).permissions;
const canModify = computed(() => permissions.value.includes('schema.modify'));
const canExecute = computed(() => permissions.value.includes('sql.execute'));

const read = ref<ObjectRead | null>(null);
/** Engines without the object editor (Oracle, core only): the definition, read-only. */
const editorClosed = computed(() => closedFeatureHint(profile.value?.type, 'objectEditor'));
const plainDefinition = ref<string | null>(null);
const definitionText = computed(() => (editorClosed.value ? plainDefinition.value : (read.value?.definition ?? null)));
const loading = ref(false);
/** Whether the read-only definition has been read (engines without the object editor). */
const loaded = ref(false);
const error = ref<{ code: string; message: string } | null>(null);
const editor = ref<InstanceType<typeof ObjectEditor> | null>(null);

const icon = computed(() => {
    switch (params.value?.objectType) {
        case 'procedure':
            return SquareTerminal;
        case 'function':
            return SquareFunction;
        case 'view':
            return Eye;
        case 'materialized_view':
            return Layers;
        default:
            return Zap;
    }
});

const heading = computed(() => {
    const current = params.value;

    if (!current) {
        return props.tab.title;
    }

    const name = `${current.schema ? `${current.schema}.` : ''}${current.name}`;

    return current.objectType === 'procedure' || current.objectType === 'function' ? `${name}(${current.arguments ?? ''})` : name;
});

/** @param discard Drop the editor's unsaved text once the definition has arrived. */
async function load(discard = false): Promise<void> {
    if (!location.value) {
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
        if (editorClosed.value) {
            await loadPlain(discard);

            return;
        }

        read.value = await objectApi.definition(location.value);

        if (discard) {
            await nextTick();
            editor.value?.discard();
        }
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'Could not load the definition.' };

        if (apiError?.code === 'not_connected') {
            await store.refreshOne(location.value.connectionId);
        }
    } finally {
        loading.value = false;
    }
}

/** The definition through the explorer (routines and triggers), without the editor. */
async function loadPlain(refresh: boolean): Promise<void> {
    const current = params.value;

    if (!current || current.objectType === 'view' || current.objectType === 'materialized_view') {
        error.value = { code: 'unsupported', message: `View definitions are not shown for ${profile.value?.engineLabel ?? 'this engine'} yet.` };

        return;
    }

    const found = await explorerApi.definition(
        current.connectionId,
        { database: current.database, schema: current.schema, type: current.objectType, name: current.lookupName, table: current.table },
        refresh,
    );
    plainDefinition.value = found?.definition ?? null;
    read.value = null;
    loaded.value = true;
}

function reloadFromServer(): void {
    if (editor.value?.dirty === true && !window.confirm('Reload the definition from the server and discard your unsaved changes?')) {
        return;
    }

    void load(true);
}

async function connect(): Promise<void> {
    if (profile.value && (await store.connect(profile.value.id))) {
        await load();
    }
}

async function copy(): Promise<void> {
    const definition = definitionText.value;

    if (!definition) {
        return;
    }

    try {
        await navigator.clipboard.writeText(definition);
        messages.push('info', `Copied the definition of “${params.value?.name}”.`);
    } catch {
        messages.push('error', 'The browser did not allow copying to the clipboard.');
    }
}

function openTable(): void {
    const current = params.value;

    if (current?.table) {
        openStructure({ connectionId: current.connectionId, database: current.database, schema: current.schema, object: current.table, objectKind: 'table' });
    }
}

function saved(next: ObjectLocation): void {
    const current = params.value;

    if (!current) {
        return;
    }

    layout.requestExplorerReload(next.connectionId, next.database, next.schema, next.kind);

    if (next.name === current.name && next.lookupName === current.lookupName) {
        void load();

        return;
    }

    // Saved under another name, or a routine's identity changed: this tab's object is
    // gone (or is the copy's original); show the saved one.
    workspace.close(props.tab.id, true);
    openObjectEditor(next, current.name === next.name ? current.arguments : null);
}

useLoadWhenActive(() => props.tab, () => load());

watch(
    () => profile.value?.state.status,
    (status) => {
        if (status === 'connected' && error.value?.code === 'not_connected') {
            void load();
        }
    },
);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="definition-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-4 py-2.5">
            <component :is="icon" class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="truncate font-mono text-[13px] font-semibold" :title="heading">{{ heading }}</h1>
                <p class="truncate text-[11.5px] text-fg-muted">
                    {{ params ? TYPE_LABELS[params.objectType] : 'Object' }}
                    <template v-if="params?.table">
                        on
                        <button type="button" class="inline-flex items-center gap-0.5 text-accent hover:underline" @click="openTable">
                            <Link2 class="size-3" />{{ params.table }}
                        </button>
                    </template>
                    <template v-if="profile"> · {{ profile.name }}</template>
                    <template v-if="params"> · {{ params.database }}</template>
                </p>
            </div>
            <div class="ml-auto flex shrink-0 gap-1.5">
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-50"
                    :disabled="!definitionText"
                    title="Copy the definition as loaded"
                    @click="copy"
                >
                    <Copy class="size-3.5" /> Copy
                </button>
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-50"
                    :disabled="loading"
                    title="Reload from the server"
                    @click="reloadFromServer"
                >
                    <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
            </div>
        </header>

        <!-- Above the editor when a reload failed: its unsaved text stays. -->
        <div v-if="error" class="flex shrink-0 flex-col items-center gap-2 px-6 text-center" :class="read?.definition ? 'border-b border-line py-3' : 'py-10'" role="alert">
            <TriangleAlert class="text-danger" :class="read?.definition ? 'size-4' : 'size-7'" :stroke-width="1.5" />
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

        <template v-if="editorClosed">
            <p class="shrink-0 border-b border-line px-4 py-1.5 text-[11.5px] text-fg-muted" data-testid="editor-unavailable">{{ editorClosed }}</p>
            <div v-if="!error && !loaded" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
                <LoaderCircle class="size-4 animate-spin" /> Loading definition…
            </div>
            <p v-else-if="!error && !plainDefinition" class="px-6 py-10 text-center text-[12.5px] text-fg-muted">
                The server did not return this object's definition. Your database account may not be allowed to read it.
            </p>
            <pre v-else-if="plainDefinition" class="min-h-0 flex-1 overflow-auto px-4 py-3 font-mono text-[12.5px] whitespace-pre" data-testid="definition-text">{{
                plainDefinition
            }}</pre>
        </template>

        <div v-else-if="!error && (!read || !location)" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
            <LoaderCircle class="size-4 animate-spin" /> Loading definition…
        </div>

        <p v-else-if="!error && read && !read.definition" class="px-6 py-10 text-center text-[12.5px] text-fg-muted" data-testid="definition-hidden">
            The server did not return this object's definition. Your database account may not be allowed to read it.
        </p>

        <ObjectEditor
            v-else-if="read?.definition && location"
            ref="editor"
            :tab-id="tab.id"
            :location="location"
            :engine="profile?.type ?? ''"
            :can-modify="canModify"
            :can-execute="canExecute"
            :definition="read.definition"
            :version="read.version"
            :info="read.info"
            :parameters="read.parameters"
            @saved="saved"
            @reload="load(true)"
        />
    </div>
</template>
