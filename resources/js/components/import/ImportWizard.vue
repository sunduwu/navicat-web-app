<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref } from 'vue';
import ImportColumnsStep from '@/components/import/ImportColumnsStep.vue';
import ImportFileStep from '@/components/import/ImportFileStep.vue';
import ImportOptionsStep from '@/components/import/ImportOptionsStep.vue';
import ImportPreviewStep from '@/components/import/ImportPreviewStep.vue';
import { importWizardKey, useImportWizard, type ImportStep } from '@/composables/useImportWizard';
import { useConnectionsStore } from '@/stores/connections';
import type { ImportTarget } from '@/types/imports';

/**
 * Import a file into a table, a new table, or run an SQL file: upload, preview, columns,
 * options. The worker reads and imports the file; after Start the page can be closed.
 */
const props = defineProps<{ target: ImportTarget }>();
const emit = defineEmits<{ close: []; started: [] }>();

const state = useImportWizard(props.target);
provide(importWizardKey, state);

const connections = useConnectionsStore();
const form = ref<HTMLFormElement | null>(null);

const STEPS: { step: ImportStep; label: string }[] = [
    { step: 'file', label: 'File' },
    { step: 'preview', label: 'Preview' },
    { step: 'columns', label: 'Columns' },
    { step: 'options', label: 'Options' },
];
const shownSteps = computed(() => (props.target.kind === 'sql' ? [STEPS[0]!, { step: 'sql' as ImportStep, label: 'Run' }] : STEPS));

const place = computed(() => [props.target.schema ?? props.target.database, props.target.table].filter(Boolean).join('.'));
const title = computed(() => {
    switch (props.target.kind) {
        case 'sql':
            return `Run SQL File — ${props.target.database}`;
        case 'new-table':
            return `Import into New Table — ${place.value}`;
        default:
            return `Import — ${place.value}`;
    }
});

const busy = computed(() => state.uploading.value || state.starting.value);
const nextLabel = computed(() => (state.step.value === 'file' ? 'Upload' : state.isLast.value ? (props.target.kind === 'sql' ? 'Run File' : 'Start Import') : 'Next'));

function close(): void {
    state.close();
    emit('close');
}

async function next(): Promise<void> {
    if (await state.next()) {
        emit('started');
        emit('close');
    }
}

onMounted(async () => {
    await nextTick();
    form.value?.querySelector<HTMLElement>('input, select')?.focus();
});

// The page or the wizard goes away: an upload in progress stops.
onBeforeUnmount(() => {
    if (!state.started.value) {
        state.close();
    }
});
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!state.starting.value && close()" @mousedown.self="!busy && close()">
        <form
            ref="form"
            role="dialog"
            aria-modal="true"
            aria-labelledby="import-title"
            class="flex max-h-[88vh] w-full max-w-[760px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="import-wizard"
            novalidate
            @submit.prevent="next"
        >
            <div class="flex items-start gap-3 border-b border-line px-4 py-3">
                <div class="min-w-0 flex-1">
                    <h2 id="import-title" class="truncate text-[13px] font-semibold" :title="title">{{ title }}</h2>
                    <p class="mt-0.5 truncate text-[12px] text-fg-muted">{{ [connections.byId(target.connectionId)?.name, target.database].filter(Boolean).join(' · ') }}</p>
                </div>
                <ol class="flex shrink-0 gap-3 text-[11.5px]" aria-label="Steps">
                    <li
                        v-for="(entry, index) in shownSteps"
                        :key="entry.step"
                        :class="entry.step === state.step.value ? 'font-semibold text-fg' : 'text-fg-subtle'"
                        :aria-current="entry.step === state.step.value ? 'step' : undefined"
                        :data-step="entry.step"
                    >
                        {{ index + 1 }} {{ entry.label }}
                    </li>
                </ol>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <ImportFileStep v-if="state.step.value === 'file'" />
                <ImportPreviewStep v-else-if="state.step.value === 'preview'" />
                <ImportColumnsStep v-else-if="state.step.value === 'columns'" />
                <ImportOptionsStep v-else />

                <p v-if="state.workerMissing.value" class="flex gap-2 text-fg-muted" data-testid="no-worker">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <span>No import worker is running on the server. The worker reads the file, also for the preview, so the import waits until one is started.</span>
                </p>
                <p v-if="state.error.value" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span class="min-w-0 break-words">{{ state.error.value }}</span>
                </p>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <span v-if="state.problem.value" class="mr-auto min-w-0 truncate text-[11.5px] text-fg-muted" :title="state.problem.value" data-testid="problem">{{ state.problem.value }}</span>
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="state.starting.value" @click="close">Cancel</button>
                <button
                    v-if="state.step.value === 'columns' || state.step.value === 'options'"
                    type="button"
                    class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover"
                    :disabled="busy"
                    data-testid="back"
                    @click="state.back()"
                >
                    Back
                </button>
                <button
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    :disabled="busy || state.problem.value !== null"
                    data-testid="next"
                >
                    <LoaderCircle v-if="busy" class="size-3.5 animate-spin" /> {{ nextLabel }}
                </button>
            </div>
        </form>
    </div>
</template>
