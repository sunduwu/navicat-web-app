<script setup lang="ts">
import { Copy, Link2, LoaderCircle, Plug, RefreshCw, SquareFunction, SquareTerminal, TriangleAlert, Zap } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { definitionParams, useObjectTabs } from '@/composables/useObjectTabs';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import type { WorkspaceTab } from '@/types/workspace';
import { TYPE_LABELS } from '@/utils/explorerNodes';

/**
 * Read-only CREATE statement of a procedure, function or trigger. Editing objects is
 * Phase 6 (object management); the SQL editor with highlighting is Phase 4.
 */
const props = defineProps<{ tab: WorkspaceTab }>();

const store = useConnectionsStore();
const messages = useMessagesStore();
const { openStructure } = useObjectTabs();

const params = computed(() => definitionParams(props.tab.params));
const profile = computed(() => (params.value ? store.byId(params.value.connectionId) : undefined));

const definition = ref<string | null>(null);
const loaded = ref(false);
const loading = ref(false);
const error = ref<{ code: string; message: string } | null>(null);

const icon = computed(() => {
    switch (params.value?.objectType) {
        case 'procedure':
            return SquareTerminal;
        case 'function':
            return SquareFunction;
        default:
            return Zap;
    }
});

const heading = computed(() => {
    const location = params.value;

    if (!location) {
        return props.tab.title;
    }

    const name = `${location.schema ? `${location.schema}.` : ''}${location.name}`;

    return location.objectType === 'trigger' ? name : `${name}(${location.arguments ?? ''})`;
});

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
        const result = await explorerApi.definition(
            location.connectionId,
            { database: location.database, schema: location.schema, type: location.objectType, name: location.lookupName, table: location.table },
            refresh,
        );
        definition.value = result.definition;
        loaded.value = true;
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'Could not load the definition.' };

        if (apiError?.code === 'not_connected') {
            await store.refreshOne(location.connectionId);
        }
    } finally {
        loading.value = false;
    }
}

async function connect(): Promise<void> {
    if (profile.value && (await store.connect(profile.value.id))) {
        await load();
    }
}

async function copy(): Promise<void> {
    if (definition.value === null) {
        return;
    }

    try {
        await navigator.clipboard.writeText(definition.value);
        messages.push('info', `Copied the definition of “${params.value?.name}”.`);
    } catch {
        messages.push('error', 'The browser did not allow copying to the clipboard.');
    }
}

function openTable(): void {
    const location = params.value;

    if (location?.table) {
        openStructure({
            connectionId: location.connectionId,
            database: location.database,
            schema: location.schema,
            object: location.table,
            objectKind: 'table',
        });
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
                    :disabled="definition === null"
                    title="Copy the definition"
                    @click="copy"
                >
                    <Copy class="size-3.5" /> Copy
                </button>
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-50"
                    :disabled="loading"
                    title="Reload from the server"
                    @click="load(true)"
                >
                    <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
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

        <div v-else-if="!loaded" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
            <LoaderCircle class="size-4 animate-spin" /> Loading definition…
        </div>

        <p v-else-if="definition === null" class="px-6 py-10 text-center text-[12.5px] text-fg-muted" data-testid="definition-hidden">
            The server did not return this object's definition. Your database account may not be allowed to read it.
        </p>

        <pre
            v-else
            class="min-h-0 flex-1 overflow-auto bg-surface-2 px-4 py-3 font-mono text-[12px] leading-relaxed whitespace-pre select-text"
            data-testid="definition-sql"
        >{{ definition }}</pre>
    </div>
</template>
