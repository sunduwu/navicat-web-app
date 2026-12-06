<script setup lang="ts">
import { LayoutPanelTop } from 'lucide-vue-next';
import { tabRegistry } from '@/components/workspace/tabRegistry';
import WorkspaceTabBar from '@/components/workspace/WorkspaceTabBar.vue';
import { useWorkspaceStore } from '@/stores/workspace';

const workspace = useWorkspaceStore();
</script>

<template>
    <section class="flex h-full min-h-0 flex-col bg-surface" aria-label="Workspace">
        <WorkspaceTabBar v-if="workspace.tabs.length > 0" />

        <div class="relative min-h-0 flex-1">
            <!-- Inactive tabs stay mounted (v-show) so their state survives tab switches. -->
            <div
                v-for="tab in workspace.tabs"
                v-show="tab.id === workspace.activeId"
                :id="`tabpanel-${tab.id}`"
                :key="tab.id"
                role="tabpanel"
                :aria-labelledby="`tab-${tab.id}`"
                class="absolute inset-0 overflow-auto"
            >
                <component :is="tabRegistry[tab.kind].component" :tab="tab" />
            </div>

            <div
                v-if="workspace.tabs.length === 0"
                class="flex h-full flex-col items-center justify-center gap-3 text-center text-fg-muted"
            >
                <LayoutPanelTop class="size-10 text-fg-subtle" :stroke-width="1.25" />
                <p class="text-[13px]">No open tabs</p>
                <button
                    type="button"
                    class="rounded border border-line px-3 py-1 text-[12px] hover:bg-hover hover:text-fg"
                    @click="workspace.open('welcome')"
                >
                    Open Welcome
                </button>
            </div>
        </div>
    </section>
</template>
