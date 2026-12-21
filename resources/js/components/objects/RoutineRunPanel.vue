<script setup lang="ts">
import { LoaderCircle, Play } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import QueryResults from '@/components/editor/QueryResults.vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import type { ObjectLocation, RoutineParameter } from '@/types/objects';
import type { QueryRun } from '@/types/query';

/**
 * Runs a procedure or function with one value per IN / INOUT parameter (or NULL). The
 * server binds the values; it never writes them into SQL. Results (every result set,
 * then the OUT / INOUT values) show in the query results panel. It runs the routine as
 * saved on the server, not the editor's unsaved text.
 */
const props = defineProps<{ location: ObjectLocation; parameters: RoutineParameter[] | null }>();

const inputs = computed(() => (props.parameters ?? []).filter((parameter) => parameter.mode !== 'OUT'));
const outputs = computed(() => (props.parameters ?? []).filter((parameter) => parameter.mode === 'OUT'));
const values = ref<string[]>([]);
const nulls = ref<boolean[]>([]);
const run = ref<QueryRun | null>(null);
const requestError = ref<{ code: string; message: string } | null>(null);
const running = ref(false);
const elapsedMs = ref(0);
let timer: ReturnType<typeof setInterval> | undefined;

watch(
    inputs,
    (parameters) => {
        values.value = parameters.map(() => '');
        nulls.value = parameters.map(() => false);
    },
    { immediate: true },
);

function label(parameter: RoutineParameter): string {
    return `${parameter.name ?? `$${parameter.position}`} (${parameter.type})`;
}

async function submit(): Promise<void> {
    if (running.value || props.parameters === null) {
        return;
    }

    running.value = true;
    requestError.value = null;
    const started = performance.now();
    elapsedMs.value = 0;
    timer = setInterval(() => (elapsedMs.value = performance.now() - started), 100);

    try {
        run.value = await objectApi.run(
            props.location,
            values.value.map((value, index) => (nulls.value[index] ? null : value)),
        );
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        run.value = null;
        requestError.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'The routine could not be run.' };
    } finally {
        clearInterval(timer);
        elapsedMs.value = performance.now() - started;
        running.value = false;
    }
}

onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="flex min-h-0 flex-col border-t border-line" data-testid="routine-run-panel">
        <p v-if="parameters === null" class="px-4 py-3 text-[12px] text-fg-muted">
            This routine's parameters could not be read (for example, a VARIADIC parameter), so it cannot be run from here. Use a query tab instead.
        </p>
        <form v-else class="flex shrink-0 flex-wrap items-end gap-3 px-3 py-2 text-[12px]" @submit.prevent="submit">
            <div v-for="(parameter, index) in inputs" :key="parameter.position" class="flex flex-col gap-0.5">
                <label :for="`run-arg-${parameter.position}`" class="font-mono text-[11.5px] text-fg-muted">
                    {{ label(parameter) }}<span v-if="parameter.mode === 'INOUT'"> · in/out</span>
                </label>
                <div class="flex items-center gap-1.5">
                    <input
                        :id="`run-arg-${parameter.position}`"
                        v-model="values[index]"
                        class="h-6 w-40 rounded border border-line bg-surface px-1.5 font-mono disabled:opacity-40"
                        :disabled="nulls[index]"
                        data-testid="run-arg"
                        autocomplete="off"
                        spellcheck="false"
                    />
                    <label class="flex items-center gap-1 text-fg-muted">
                        <input v-model="nulls[index]" type="checkbox" data-testid="run-arg-null" /> NULL
                    </label>
                </div>
            </div>
            <p v-if="outputs.length > 0" class="self-center text-fg-muted">
                Returned after the run: <span class="font-mono">{{ outputs.map(label).join(', ') }}</span>
            </p>
            <p v-if="inputs.length === 0 && outputs.length === 0" class="self-center text-fg-muted">No parameters.</p>
            <button
                type="submit"
                class="ml-auto flex h-6 items-center gap-1.5 rounded bg-accent px-2.5 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                :disabled="running"
                data-testid="run-submit"
                title="Run the routine as saved on the server"
            >
                <LoaderCircle v-if="running" class="size-3.5 animate-spin" />
                <Play v-else class="size-3.5" />
                Run
            </button>
        </form>
        <div v-if="run || requestError || running" class="h-64 min-h-0 border-t border-line">
            <QueryResults :run="run" :request-error="requestError" :running="running" :elapsed-ms="elapsedMs" :export-name="location.name ?? 'routine'" :connection-id="location.connectionId" />
        </div>
    </div>
</template>
