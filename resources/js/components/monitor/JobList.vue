<script setup lang="ts">
import { computed } from 'vue';
import type { ConnectionJob, JobData } from '@/types/monitor';

/** Exports, imports, backups and restores of every user that run or wait on the connection. */
const props = defineProps<{ data: JobData; search: string }>();

const KINDS: Record<ConnectionJob['kind'], string> = { export: 'Export', import: 'Import', backup: 'Backup', restore: 'Restore' };
const WORKER: Record<string, string> = { online: 'A worker is running.', busy: 'A worker is running and works on a job.' };

const shown = computed(() => {
    const needle = props.search.trim().toLowerCase();

    return needle === '' ? props.data.jobs : props.data.jobs.filter((job) => [KINDS[job.kind], job.name, job.user, job.status].some((text) => text.toLowerCase().includes(needle)));
});

const time = (value: string | null): string => (value === null ? '–' : new Date(value).toLocaleString());
</script>

<template>
    <div class="min-h-0 flex-1 overflow-auto">
        <p class="border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">
            {{ WORKER[data.worker.status] ?? 'No worker is running: these jobs wait until one is started on the server.' }}
        </p>
        <p v-if="shown.length === 0" class="px-6 py-10 text-center text-[12.5px] text-fg-muted">
            {{ data.jobs.length === 0 ? 'No export, import, backup or restore runs or waits on this connection.' : 'Nothing matches the search.' }}
        </p>
        <table v-else class="w-full border-collapse text-left text-[12.5px]">
            <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                <tr>
                    <th v-for="heading in ['Type', 'Name', 'User', 'Status', 'Progress', 'Started']" :key="heading" class="border-b border-line px-3 py-1.5 font-semibold">{{ heading }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="job in shown" :key="`${job.kind}:${job.id}`" class="hover:bg-surface-2">
                    <td class="border-b border-line px-3 py-1">{{ KINDS[job.kind] }}</td>
                    <td class="max-w-72 truncate border-b border-line px-3 py-1 font-medium" :title="job.name">{{ job.name }}</td>
                    <td class="border-b border-line px-3 py-1">{{ job.user }}</td>
                    <td class="border-b border-line px-3 py-1">{{ job.status }}</td>
                    <td class="border-b border-line px-3 py-1 tabular-nums">{{ job.progress ?? '–' }}</td>
                    <td class="border-b border-line px-3 py-1 whitespace-nowrap text-fg-muted">{{ time(job.startedAt) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
