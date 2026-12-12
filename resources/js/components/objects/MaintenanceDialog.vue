<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import type { MaintenanceAction } from '@/types/objects';

/**
 * Analyze, optimize or vacuum a table from the explorer. Shows the server's dry run
 * first; after running, the engine's own messages (MySQL reports per-table status).
 */
const props = defineProps<{
    action: MaintenanceAction;
    location: { connectionId: number; database: string; schema: string | null; table: string };
}>();

const emit = defineEmits<{ close: [] }>();

const sql = ref<string[] | null>(null);
const warnings = ref<string[]>([]);
const previewError = ref<string | null>(null);
const error = ref<string | null>(null);
const running = ref(false);
const result = ref<string[] | null>(null);

const label = computed(() => ({ analyze: 'Analyze', optimize: 'Optimize', vacuum: 'Vacuum' })[props.action]);
const qualified = computed(() => (props.location.schema ? `${props.location.schema}.${props.location.table}` : props.location.table));
const table = computed(() => ({ database: props.location.database, schema: props.location.schema, table: props.location.table }));

onMounted(async () => {
    try {
        const plan = await objectApi.maintenance(props.location.connectionId, table.value, props.action, true);

        if ('statements' in plan) {
            sql.value = plan.statements;
            warnings.value = plan.warnings.map((warning) => warning.message);
        }
    } catch (caught) {
        previewError.value = caught instanceof ApiError ? caught.message : 'Could not prepare the SQL.';
    }
});

async function run(): Promise<void> {
    if (running.value || sql.value === null) {
        return;
    }

    running.value = true;
    error.value = null;

    try {
        const outcome = await objectApi.maintenance(props.location.connectionId, table.value, props.action, false);
        result.value = 'messages' in outcome ? outcome.messages : [];
    } catch (caught) {
        error.value = caught instanceof ApiError ? caught.message : 'The request failed.';
    } finally {
        running.value = false;
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!running && emit('close')" @mousedown.self="!running && emit('close')">
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="maintenance-title"
            class="flex max-h-[85vh] w-full max-w-[560px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="maintenance-dialog"
            @submit.prevent="run"
        >
            <div class="border-b border-line px-4 py-3">
                <h2 id="maintenance-title" class="text-[13px] font-semibold">{{ label }} Table</h2>
                <p class="mt-0.5 truncate text-[12px] text-fg-muted">{{ location.database }} · {{ qualified }}</p>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <p class="flex gap-2 text-fg-muted">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <span>On a large table this may take a long time, and the engine may lock the table while it runs.</span>
                </p>
                <ul v-if="warnings.length > 0" class="space-y-1">
                    <li v-for="(warning, index) in warnings" :key="index" class="flex gap-2">
                        <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                        <span>{{ warning }}</span>
                    </li>
                </ul>

                <div>
                    <p class="mb-1 text-[11.5px] font-semibold text-fg-muted">SQL</p>
                    <pre
                        v-if="sql"
                        class="rounded border border-line bg-surface px-3 py-2 font-mono text-[12px] whitespace-pre-wrap"
                        data-testid="action-sql"
                    >{{ sql.map((statement) => `${statement};`).join('\n') }}</pre>
                    <p v-else-if="previewError" class="text-fg-muted">{{ previewError }}</p>
                    <p v-else class="flex items-center gap-1.5 text-fg-muted"><LoaderCircle class="size-3.5 animate-spin" /> Preparing…</p>
                </div>

                <div v-if="result">
                    <p class="mb-1 text-[11.5px] font-semibold text-fg-muted">Result</p>
                    <ul class="rounded border border-line bg-surface px-3 py-2 font-mono text-[12px]" data-testid="maintenance-messages">
                        <li v-for="(message, index) in result" :key="index">{{ message }}</li>
                        <li v-if="result.length === 0">Done.</li>
                    </ul>
                </div>

                <p v-if="error" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span>{{ error }}</span>
                </p>
            </div>

            <div class="flex justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="running" @click="emit('close')">
                    {{ result ? 'Close' : 'Cancel' }}
                </button>
                <button
                    v-if="!result"
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    :disabled="running || sql === null"
                    data-testid="action-confirm"
                >
                    <LoaderCircle v-if="running" class="size-3.5 animate-spin" />
                    {{ label }}
                </button>
            </div>
        </form>
    </div>
</template>
