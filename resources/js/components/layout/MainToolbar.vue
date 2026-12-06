<script setup lang="ts">
import { useAppCommands, type AppCommand } from '@/composables/useAppCommands';

const { commands } = useAppCommands();

/** Navicat-style large-icon toolbar. Unimplemented features are visibly disabled with their roadmap phase. */
const groups: AppCommand[][] = [
    [commands.newConnection, commands.newQuery],
    [commands.newTable, commands.newView, commands.newFunction],
    [commands.importWizard, commands.exportWizard, commands.backup, commands.userManagement],
    [commands.openEngines],
];

function shortLabel(command: AppCommand): string {
    return command.label.replace('…', '').replace('New ', '').replace(' Wizard', '').replace('Database ', '');
}
</script>

<template>
    <div class="flex h-14 shrink-0 items-stretch gap-1 border-b border-line bg-surface px-2 py-1 select-none" role="toolbar" aria-label="Main toolbar">
        <template v-for="(group, groupIndex) in groups" :key="groupIndex">
            <div v-if="groupIndex > 0" class="mx-1 my-1.5 w-px bg-line" aria-hidden="true" />
            <button
                v-for="command in group"
                :key="command.id"
                type="button"
                :disabled="command.unavailable !== undefined"
                :title="command.unavailable ? `${command.label} — ${command.unavailable}` : command.label"
                :aria-label="command.label"
                class="flex w-16 flex-col items-center justify-center gap-0.5 rounded text-[11px] text-fg-muted enabled:hover:bg-hover enabled:hover:text-fg disabled:cursor-not-allowed disabled:opacity-40"
                @click="command.run?.()"
            >
                <component :is="command.icon" class="size-5" :stroke-width="1.5" />
                <span class="max-w-full truncate">{{ shortLabel(command) }}</span>
            </button>
        </template>
    </div>
</template>
