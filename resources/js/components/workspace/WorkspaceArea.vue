<script setup lang="ts">
import { LayoutPanelTop, TriangleAlert } from 'lucide-vue-next';
import { nextTick, ref, watch } from 'vue';
import { tabRegistry } from '@/components/workspace/tabRegistry';
import WorkspaceTabBar from '@/components/workspace/WorkspaceTabBar.vue';
import { useWorkspaceStore } from '@/stores/workspace';

const workspace = useWorkspaceStore();
const cancelButton = ref<HTMLButtonElement | null>(null);

watch(
    () => workspace.pendingClose,
    async (pending) => {
        if (pending) {
            await nextTick();
            cancelButton.value?.focus();
        }
    },
);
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

        <!-- Closing tabs that hold unsaved work -->
        <div
            v-if="workspace.pendingClose"
            class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4"
            @keydown.escape="workspace.cancelPendingClose()"
            @mousedown.self="workspace.cancelPendingClose()"
        >
            <div
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="close-tab-title"
                aria-describedby="close-tab-text"
                class="w-full max-w-[420px] rounded-md border border-line-strong bg-surface-2 p-4 shadow-2xl"
            >
                <div class="flex gap-3">
                    <TriangleAlert class="size-5 shrink-0 text-warning" />
                    <div class="space-y-1.5 text-[12.5px]">
                        <h2 id="close-tab-title" class="text-[13px] font-semibold">Unsaved changes</h2>
                        <p id="close-tab-text" class="text-fg-muted">{{ workspace.pendingClose.message }}</p>
                    </div>
                </div>
                <div class="mt-4 flex justify-end gap-2 text-[12.5px]">
                    <button ref="cancelButton" type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="workspace.cancelPendingClose()">
                        Keep Editing
                    </button>
                    <button type="button" class="h-7 rounded bg-danger px-3 font-medium text-white hover:opacity-90" @click="workspace.confirmPendingClose()">
                        Discard and Close
                    </button>
                </div>
            </div>
        </div>
    </section>
</template>
