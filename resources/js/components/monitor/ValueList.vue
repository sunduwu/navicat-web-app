<script setup lang="ts">
import { computed } from 'vue';
import type { ServerValue } from '@/types/monitor';

/** The server's status values or variables, read-only. */
const props = defineProps<{ values: ServerValue[]; search: string }>();

const shown = computed(() => {
    const needle = props.search.trim().toLowerCase();

    return needle === '' ? props.values : props.values.filter((item) => item.name.toLowerCase().includes(needle) || (item.value ?? '').toLowerCase().includes(needle));
});
</script>

<template>
    <div class="min-h-0 flex-1 overflow-auto">
        <p v-if="shown.length === 0" class="px-6 py-10 text-center text-[12.5px] text-fg-muted">{{ values.length === 0 ? 'The server gave no values.' : 'Nothing matches the search.' }}</p>
        <table v-else class="w-full border-collapse text-left text-[12.5px]">
            <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                <tr>
                    <th class="border-b border-line px-3 py-1.5 font-semibold">Name</th>
                    <th class="w-full border-b border-line px-3 py-1.5 font-semibold">Value</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="item in shown" :key="item.name" class="align-top hover:bg-surface-2">
                    <td class="border-b border-line px-3 py-1 font-mono text-[12px] whitespace-nowrap">{{ item.name }}</td>
                    <td class="border-b border-line px-3 py-1 font-mono text-[12px] break-all">{{ item.value ?? '–' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
