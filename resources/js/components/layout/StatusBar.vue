<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Bell, PlugZap, Unplug } from 'lucide-vue-next';
import { computed } from 'vue';
import { useTheme } from '@/composables/useTheme';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';

const page = usePage();
const workspace = useWorkspaceStore();
const messages = useMessagesStore();
const layout = useLayoutStore();
const theme = useTheme();

const connectionsStore = useConnectionsStore();

const environment = computed(() => page.props.app.environment);
const connected = computed(() => connectionsStore.items.filter((profile) => profile.state.status === 'connected'));

/** Oracle keeps its commit model in the SQL editor: a reminder on its query tabs. */
const oracleQueryTab = computed(() => {
    const tab = workspace.activeTab;
    const id = tab?.kind === 'query' ? tab.params.connectionId : null;

    return typeof id === 'number' && connectionsStore.byId(id)?.type === 'oracle';
});
</script>

<template>
    <footer
        class="flex h-6 shrink-0 items-center gap-3 overflow-hidden border-t border-line bg-chrome px-2 text-[11.5px] whitespace-nowrap text-fg-muted select-none"
        role="status"
    >
        <span
            class="flex shrink-0 items-center gap-1"
            :title="connected.length > 0 ? connected.map((profile) => profile.name).join(', ') : 'Connect from the explorer'"
            data-testid="status-connections"
        >
            <PlugZap v-if="connected.length > 0" class="size-3 text-success" />
            <Unplug v-else class="size-3" />
            <template v-if="connected.length === 1">Connected: {{ connected[0]?.name }}</template>
            <template v-else-if="connected.length > 1">{{ connected.length }} connections active</template>
            <template v-else>No active connection</template>
        </span>
        <span class="h-3 w-px bg-line" aria-hidden="true" />
        <span class="shrink-0">{{ workspace.tabs.length }} {{ workspace.tabs.length === 1 ? 'tab' : 'tabs' }}</span>
        <span v-if="workspace.activeTab" class="min-w-0 truncate">· {{ workspace.activeTab.title }}</span>
        <span
            v-if="oracleQueryTab"
            class="shrink-0 rounded bg-warning/15 px-1.5 text-[10.5px] font-medium text-warning"
            title="Autocommit is off: changes not committed in a run are rolled back at its end"
            data-testid="status-commit-model"
            >Oracle: changes need COMMIT</span
        >

        <div class="ml-auto flex shrink-0 items-center gap-3">
            <button
                type="button"
                class="flex items-center gap-1 rounded px-1 hover:bg-hover hover:text-fg"
                :title="layout.outputVisible ? 'Hide messages (Ctrl+J)' : 'Show messages (Ctrl+J)'"
                @click="layout.toggleOutput()"
            >
                <Bell class="size-3" />
                Messages
                <span
                    v-if="messages.unread > 0"
                    class="rounded-full bg-accent px-1.5 text-[10px] leading-4 font-semibold text-accent-fg"
                >
                    {{ messages.unread }}
                </span>
            </button>
            <span
                v-if="environment !== 'production'"
                class="rounded bg-warning/15 px-1.5 text-[10.5px] font-medium text-warning uppercase"
                title="Application environment"
            >
                {{ environment }}
            </span>
            <span>{{ page.props.auth.user?.roleLabel }}</span>
            <span class="capitalize">{{ theme.resolved.value }}</span>
            <span>v{{ page.props.app.version }}</span>
        </div>
    </footer>
</template>
