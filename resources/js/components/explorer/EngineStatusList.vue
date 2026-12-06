<script setup lang="ts">
import { ChevronDown } from 'lucide-vue-next';
import { ref } from 'vue';
import { useWorkspaceStore } from '@/stores/workspace';
import type { DatabaseEngine } from '@/types';
import { engineStatus } from '@/utils/engines';

defineProps<{
    engines: DatabaseEngine[];
}>();

const workspace = useWorkspaceStore();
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
            </li>
        </ul>
    </section>
</template>
