<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import ChangePasswordRequired from '@/components/dialogs/ChangePasswordRequired.vue';
import BackupDialog from '@/components/backup/BackupDialog.vue';
import RestoreDialog from '@/components/backup/RestoreDialog.vue';
import ScheduleDialog from '@/components/backup/ScheduleDialog.vue';
import ExportDialog from '@/components/export/ExportDialog.vue';
import ImportWizard from '@/components/import/ImportWizard.vue';
import MainToolbar from '@/components/layout/MainToolbar.vue';
import MenuBar from '@/components/layout/MenuBar.vue';
import OutputPanel from '@/components/layout/OutputPanel.vue';
import StatusBar from '@/components/layout/StatusBar.vue';
import ContextMenu from '@/components/ui/ContextMenu.vue';
import { SHORTCUTS, useAppCommands } from '@/composables/useAppCommands';
import { useResizable } from '@/composables/useResizable';
import { useShortcuts } from '@/composables/useShortcuts';
import { useBackupsStore } from '@/stores/backups';
import { useExportsStore } from '@/stores/exports';
import { useImportsStore } from '@/stores/imports';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';

const page = usePage();
/** Phase 9A: an administrator-set password must be changed first (the API answers 409 until then). */
const mustChangePassword = computed(() => page.props.auth.user?.mustChangePassword === true);
const layout = useLayoutStore();
const messages = useMessagesStore();
const workspace = useWorkspaceStore();
const exports = useExportsStore();
const imports = useImportsStore();
const backups = useBackupsStore();
const { commands } = useAppCommands();

const sidebar = useResizable({ storageKey: 'dbstudio.sidebar.width', initial: 280, min: 200, max: 640 });
const output = useResizable({
    storageKey: 'dbstudio.output.height',
    initial: 180,
    min: 90,
    max: 600,
    axis: 'y',
    invert: true,
});

useShortcuts([
    { keys: SHORTCUTS.toggleExplorer, handler: commands.toggleExplorer.run, allowInInputs: true },
    { keys: SHORTCUTS.toggleOutput, handler: commands.toggleOutput.run, allowInInputs: true },
    { keys: SHORTCUTS.focusExplorerSearch, handler: commands.focusExplorerSearch.run },
    { keys: SHORTCUTS.closeTab, handler: commands.closeTab.run, allowInInputs: true },
    { keys: SHORTCUTS.closeAllTabs, handler: commands.closeAllTabs.run, allowInInputs: true },
    { keys: SHORTCUTS.nextTab, handler: commands.nextTab.run, allowInInputs: true },
    { keys: SHORTCUTS.previousTab, handler: commands.previousTab.run, allowInInputs: true },
    { keys: SHORTCUTS.toggleTheme, handler: commands.toggleTheme.run, allowInInputs: true },
    { keys: SHORTCUTS.openSettings, handler: commands.openSettings.run, allowInInputs: true },
    { keys: SHORTCUTS.openShortcuts, handler: commands.openShortcuts.run, allowInInputs: true },
    { keys: SHORTCUTS.newQuery, handler: () => commands.newQuery.run?.(), allowInInputs: true },
]);

if (page.props.auth.user) {
    workspace.hydrate(page.props.auth.user.id);
}

// Server flash messages → Messages panel.
watch(
    () => page.props.flash,
    (flash) => {
        if (flash.success) {
            messages.push('success', flash.success);
        }

        if (flash.error) {
            messages.push('error', flash.error);
        }
    },
    { immediate: true, deep: true },
);

let removeExceptionListener: (() => void) | undefined;
let removeNetworkErrorListener: (() => void) | undefined;

onMounted(() => {
    messages.push('info', `Signed in as ${page.props.auth.user?.name} (${page.props.auth.user?.roleLabel}).`);

    if (page.props.auth.permissions.includes('data.export') && !mustChangePassword.value) {
        exports.startWatching();
    }

    if (page.props.auth.permissions.includes('data.import') && !mustChangePassword.value) {
        imports.startWatching();
    }

    const permissions = page.props.auth.permissions;
    if ((permissions.includes('database.backup') || permissions.includes('database.restore')) && !mustChangePassword.value) {
        backups.startWatching();
    }

    removeExceptionListener = router.on('httpException', (event) => {
        messages.push('error', `Request failed with HTTP ${event.detail.response.status}.`);
    });
    removeNetworkErrorListener = router.on('networkError', () => {
        messages.push('error', 'Network error: the server could not be reached.');
        layout.outputVisible = true;
    });
});

onBeforeUnmount(() => {
    exports.stopWatching();
    backups.stopWatching();
    imports.stopWatching();
    removeExceptionListener?.();
    removeNetworkErrorListener?.();
});

function onHandleKeydown(event: KeyboardEvent, resizer: typeof sidebar, axis: 'x' | 'y'): void {
    const step = event.shiftKey ? 40 : 10;
    const grow = axis === 'x' ? 'ArrowRight' : 'ArrowUp';
    const shrink = axis === 'x' ? 'ArrowLeft' : 'ArrowDown';

    if (event.key === grow) {
        event.preventDefault();
        resizer.nudge(step);
    } else if (event.key === shrink) {
        event.preventDefault();
        resizer.nudge(-step);
    }
}
</script>

<template>
    <div class="flex h-full flex-col">
        <MenuBar />
        <MainToolbar />

        <div class="flex min-h-0 flex-1">
            <div
                v-show="layout.explorerVisible"
                class="h-full min-w-0 shrink-0 border-r border-line"
                :style="{ width: `${sidebar.size.value}px` }"
                data-testid="explorer-region"
            >
                <slot name="explorer" />
            </div>
            <div
                v-show="layout.explorerVisible"
                role="separator"
                aria-orientation="vertical"
                aria-label="Resize explorer"
                :aria-valuenow="Math.round(sidebar.size.value)"
                tabindex="0"
                class="-ml-[3px] w-[5px] shrink-0 cursor-col-resize hover:bg-accent/40 focus-visible:bg-accent/60"
                :class="sidebar.resizing.value ? 'bg-accent/60' : ''"
                style="z-index: 10"
                @pointerdown="sidebar.startResize"
                @dblclick="sidebar.reset()"
                @keydown="onHandleKeydown($event, sidebar, 'x')"
            />

            <div class="-ml-[2px] flex min-h-0 min-w-0 flex-1 flex-col">
                <main class="min-h-0 flex-1">
                    <slot />
                </main>

                <template v-if="layout.outputVisible">
                    <div
                        role="separator"
                        aria-orientation="horizontal"
                        aria-label="Resize messages panel"
                        :aria-valuenow="Math.round(output.size.value)"
                        tabindex="0"
                        class="h-[5px] shrink-0 cursor-row-resize border-t border-line hover:bg-accent/40 focus-visible:bg-accent/60"
                        :class="output.resizing.value ? 'bg-accent/60' : ''"
                        @pointerdown="output.startResize"
                        @dblclick="output.reset()"
                        @keydown="onHandleKeydown($event, output, 'y')"
                    />
                    <div class="shrink-0" :style="{ height: `${output.size.value}px` }">
                        <OutputPanel />
                    </div>
                </template>
            </div>
        </div>

        <StatusBar />
        <ContextMenu />
        <ExportDialog v-if="exports.dialog" :target="exports.dialog" @close="exports.closeDialog()" />
        <BackupDialog v-if="backups.dialog" :target="backups.dialog" @close="backups.closeDialog()" />
        <RestoreDialog v-if="backups.restoreDialog" :backup="backups.restoreDialog" @close="backups.closeRestore()" />
        <ScheduleDialog v-if="backups.scheduleDialog" :target="backups.scheduleDialog" @close="backups.closeSchedule()" />
        <ImportWizard v-if="imports.wizard" :target="imports.wizard" @close="imports.closeWizard()" @started="workspace.open('imports')" />
        <ChangePasswordRequired v-if="mustChangePassword" :reset="page.props.auth.user?.passwordResetByAdmin === true" />
    </div>
</template>
