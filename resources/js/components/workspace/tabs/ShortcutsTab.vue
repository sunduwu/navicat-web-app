<script setup lang="ts">
import { EDITOR_SHORTCUTS, useAppCommands, type AppCommand } from '@/composables/useAppCommands';

const { commands } = useAppCommands();

const groups: { title: string; items: AppCommand[] }[] = [
    {
        title: 'Workspace',
        items: [commands.newQuery, commands.closeTab, commands.closeAllTabs, commands.nextTab, commands.previousTab],
    },
    {
        title: 'SQL Editor',
        items: EDITOR_SHORTCUTS.map((entry, index) => ({ id: `editor-${index}`, label: entry.label, shortcut: entry.shortcut })),
    },
    {
        title: 'Layout',
        items: [commands.toggleExplorer, commands.toggleOutput, commands.focusExplorerSearch, commands.toggleTheme],
    },
    {
        title: 'General',
        items: [commands.openSettings, commands.openShortcuts],
    },
];
</script>

<template>
    <div class="max-w-2xl px-6 py-6">
        <h1 class="text-lg font-semibold">Keyboard Shortcuts</h1>
        <p class="mt-1 text-fg-muted">On macOS, Ctrl also matches ⌘. Explorer: arrow keys navigate, Enter opens.</p>

        <section v-for="group in groups" :key="group.title" class="mt-5">
            <h2 class="mb-1.5 text-[11px] font-semibold tracking-wide text-fg-muted uppercase">{{ group.title }}</h2>
            <dl class="divide-y divide-line rounded-md border border-line">
                <div v-for="command in group.items" :key="command.id" class="flex items-center px-3 py-1.5">
                    <dt class="flex-1">{{ command.label }}</dt>
                    <dd>
                        <kbd
                            v-for="key in command.shortcut?.split('+')"
                            :key="key"
                            class="ml-1 rounded border border-line-strong bg-surface-2 px-1.5 py-px font-sans text-[11px]"
                        >
                            {{ key }}
                        </kbd>
                    </dd>
                </div>
            </dl>
        </section>
    </div>
</template>
