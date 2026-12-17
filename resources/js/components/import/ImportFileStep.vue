<script setup lang="ts">
import { computed } from 'vue';
import { useImportWizardState } from '@/composables/useImportWizard';
import type { ImportFormat } from '@/types/imports';
import { formatBytes } from '@/utils/resultFormat';

const state = useImportWizardState();

const FORMATS: { value: ImportFormat; label: string }[] = [
    { value: 'csv', label: 'CSV' },
    { value: 'txt', label: 'TXT (tab-separated)' },
    { value: 'json', label: 'JSON' },
    { value: 'xml', label: 'XML' },
    { value: 'xlsx', label: 'Excel (XLSX)' },
];

const accept = computed(() => (state.target.kind === 'sql' ? '.sql,.txt' : '.csv,.tsv,.txt,.json,.jsonl,.ndjson,.xml,.xlsx'));
const percent = computed(() => {
    const size = state.file.value?.size ?? 0;

    return size === 0 ? 0 : Math.floor((state.sent.value / size) * 100);
});

function onFile(event: Event): void {
    state.chooseFile((event.target as HTMLInputElement).files?.[0] ?? null);
}
</script>

<template>
    <div class="space-y-3">
        <label class="block">
            <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">File</span>
            <input type="file" :accept="accept" class="block w-full text-[12px]" :disabled="state.uploading.value" data-field="file" @change="onFile" />
        </label>

        <p v-if="state.file.value" class="text-fg-muted" data-testid="file-info">{{ state.file.value.name }} · {{ formatBytes(state.file.value.size) }}</p>

        <label v-if="state.target.kind !== 'sql'" class="block max-w-[260px]">
            <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Format</span>
            <select v-model="state.format.value" class="h-7 w-full rounded border border-line bg-surface px-2" :disabled="state.uploading.value" data-field="format">
                <option v-for="entry in FORMATS" :key="entry.value" :value="entry.value">{{ entry.label }}</option>
            </select>
        </label>

        <div v-if="state.uploading.value" class="space-y-1" data-testid="upload-progress">
            <div class="h-1.5 overflow-hidden rounded bg-surface">
                <div class="h-full bg-accent transition-[width]" :style="{ width: `${percent}%` }" />
            </div>
            <p class="text-[11.5px] text-fg-muted">Uploading… {{ percent }}% — closing the page stops the upload.</p>
        </div>

        <p class="text-[11.5px] text-fg-muted">
            <template v-if="state.target.kind === 'sql'">The statements run one at a time on this connection, in the order of the file.</template>
            <template v-else>The file is uploaded, then read by the server. Nothing is written before Start Import.</template>
        </p>
    </div>
</template>
