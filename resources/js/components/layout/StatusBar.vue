<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Bell, Unplug } from 'lucide-vue-next';
import { computed } from 'vue';
import { useTheme } from '@/composables/useTheme';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';

const page = usePage();
const workspace = useWorkspaceStore();
const messages = useMessagesStore();
const layout = useLayoutStore();
const theme = useTheme();

const environment = computed(() => page.props.app.environment);
</script>

<template>
    <footer
        class="flex h-6 shrink-0 items-center gap-3 border-t border-line bg-chrome px-2 text-[11.5px] text-fg-muted select-none"
        role="status"
    >
        <span class="flex items-center gap-1" title="Connections are available from Phase 2">
            <Unplug class="size-3" />
            No active connection
        </span>
        <span class="h-3 w-px bg-line" aria-hidden="true" />
        <span>{{ workspace.tabs.length }} {{ workspace.tabs.length === 1 ? 'tab' : 'tabs' }}</span>
        <span v-if="workspace.activeTab" class="truncate">· {{ workspace.activeTab.title }}</span>

        <div class="ml-auto flex items-center gap-3">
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
