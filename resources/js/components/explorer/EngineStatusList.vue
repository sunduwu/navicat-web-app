<script setup lang="ts">
import { ChevronDown } from 'lucide-vue-next';
import { ref } from 'vue';
import { useWorkspaceStore } from '@/stores/workspace';
import type { DatabaseEngine } from '@/types';
import { toolVersion } from '@/utils/backups';
import { engineStatus } from '@/utils/engines';

defineProps<{
    engines: DatabaseEngine[];
}>();

const workspace = useWorkspaceStore();

/** Phase 9B: how this server backs the engine up (its tools and their versions), or why it cannot. */
function backupLine(engine: DatabaseEngine): string | null {
    if (!engine.available || engine.backup === undefined) {
        return null;
    }

    if (!engine.backup.available) {
        return `Backups: ${engine.backup.reason ?? 'not available'}`;
    }

    const tools = engine.backup.tools.map((tool) => [tool.tool, toolVersion(tool.version)].filter(Boolean).join(' '));

    return `Backups: ${tools.length > 0 ? tools.join(', ') : 'built in'}`;
}
const open = ref(localStorage.getItem('dbstudio.explorer.engines') !== 'collapsed');

function toggle(): void {
    open.value = !open.value;
    localStorage.setItem('dbstudio.explorer.engines', open.value ? 'open' : 'collapsed');
}
</script>

<template>
    <section class="shrink-0 border-t border-line" aria-label="Database engines">
        <button
            type="button"
            class="flex h-7 w-full items-center gap-1 bg-surface-2 px-2 text-[11px] font-semibold tracking-wide text-fg-muted uppercase hover:text-fg"
            :aria-expanded="open"
            @click="toggle"
        >
            <ChevronDown class="size-3 transition-transform" :class="open ? '' : '-rotate-90'" />
            Engines
        </button>
        <ul v-if="open" class="max-h-48 overflow-auto py-1">
            <li v-for="engine in engines" :key="engine.type">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 px-3 py-0.5 text-left text-[12px] hover:bg-hover"
                    :title="engineStatus(engine).description"
                    @click="workspace.open('engines')"
                >
                    <span class="size-2 shrink-0 rounded-full" :class="engineStatus(engine).dotClass" />
                    <span class="flex-1 truncate">{{ engine.label }}</span>
                    <span class="text-[10.5px] text-fg-subtle">{{ engineStatus(engine).short }}</span>
                </button>
                <p
                    v-if="backupLine(engine)"
                    class="truncate pr-3 pl-7 text-[10.5px]"
                    :class="engine.backup?.available ? 'text-fg-subtle' : 'text-warning'"
                    :title="backupLine(engine) ?? undefined"
                    data-testid="engine-backup"
                >
                    {{ backupLine(engine) }}
                </p>
            </li>
        </ul>
    </section>
</template>
