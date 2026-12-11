<script setup lang="ts">
import { FileCode2, LoaderCircle, RefreshCw, Save, TriangleAlert, Undo2 } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ColumnsEditor from '@/components/designer/ColumnsEditor.vue';
import ForeignKeysEditor from '@/components/designer/ForeignKeysEditor.vue';
import IndexesEditor from '@/components/designer/IndexesEditor.vue';
import SchemaReviewDialog from '@/components/designer/SchemaReviewDialog.vue';
import TableOptionsEditor from '@/components/designer/TableOptionsEditor.vue';
import { useTableDesigner } from '@/composables/useTableDesigner';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { TableLocation } from '@/types/data';
import type { ReferencingForeignKey, SchemaChangeRequest, SchemaEditorInfo, SchemaFailureDetails, SchemaPlan, SchemaTarget, TableDefinition } from '@/types/schema';

/**
 * The table designer: edits a table's columns, indexes, foreign keys and options, then
 * previews the DDL and applies exactly the previewed plan. `location.table` is null when
 * creating a table. The server re-checks everything; a table changed by someone else
 * since it was loaded is refused (stale banner) instead of being overwritten.
 */
const props = defineProps<{
    tabId: string;
    connectionId: number;
    location: SchemaTarget;
    definition: TableDefinition | null;
    version: string | null;
    info: SchemaEditorInfo;
    /** Foreign keys of other tables that reference this one. */
    referencedBy?: ReferencingForeignKey[];
}>();

const emit = defineEmits<{ saved: [location: TableLocation]; reload: [] }>();

type Section = 'columns' | 'indexes' | 'foreignKeys' | 'options';

const workspace = useWorkspaceStore();
const messages = useMessagesStore();
const designer = useTableDesigner(props.definition, props.info);

const section = ref<Section>('columns');
const review = ref<{ plan: SchemaPlan; mode: 'preview' | 'apply'; request: SchemaChangeRequest } | null>(null);
const previewing = ref(false);
const applying = ref(false);
const stale = ref<string | null>(null);
const failure = ref<{ message: string; applied: string[]; failedIndex: number | null; total: number } | null>(null);
const error = ref<string | null>(null);
const showProblems = ref(false);

const creating = computed(() => props.location.table === null);
const sections = computed<{ id: Section; label: string; count: number | null }[]>(() => [
    { id: 'columns', label: 'Columns', count: designer.model.columns.length },
    { id: 'indexes', label: 'Indexes', count: designer.model.indexes.length },
    { id: 'foreignKeys', label: 'Foreign Keys', count: designer.model.foreignKeys.length },
    { id: 'options', label: 'Options', count: null },
]);

// A new definition from the server (reload, saved): start again from it.
watch(
    () => props.version,
    () => {
        designer.reset(props.definition);
        stale.value = null;
    },
);

function request(): SchemaChangeRequest {
    return {
        database: props.location.database,
        schema: props.location.schema,
        table: props.location.table,
        definition: designer.toDesired(),
        baseVersion: props.version,
    };
}

function handle(caught: unknown): void {
    const apiError = caught instanceof ApiError ? caught : null;

    if (apiError?.code === 'schema_stale') {
        stale.value = apiError.message;
        review.value = null;
    } else if (apiError?.code === 'preview_mismatch') {
        review.value = null;
        error.value = `${apiError.message} Preview the changes again.`;
    } else if (apiError?.code === 'validation_failed') {
        error.value = Object.values(apiError.fieldErrors).flat()[0] ?? apiError.message;
    } else {
        error.value = apiError?.message ?? 'The request failed.';
    }
}

async function preview(mode: 'preview' | 'apply'): Promise<void> {
    if (designer.problems.value.length > 0) {
        showProblems.value = true;

        return;
    }

    showProblems.value = false;
    error.value = null;
    failure.value = null;
    previewing.value = true;

    try {
        const change = request();
        const plan = await schemaApi.preview(props.connectionId, change);

        if (plan.empty && mode === 'apply') {
            messages.push('info', 'There are no changes to save.');
        } else {
            review.value = { plan, mode, request: change };
        }
    } catch (caught) {
        handle(caught);
    } finally {
        previewing.value = false;
    }
}

async function apply(): Promise<void> {
    const current = review.value;

    if (!current) {
        return;
    }

    applying.value = true;

    try {
        const result = await schemaApi.apply(props.connectionId, { ...current.request, planHash: current.plan.planHash });
        const table = result.definition?.name ?? current.request.definition.name;
        review.value = null;
        messages.push('success', `Saved “${table}” (${result.applied.length} statement${result.applied.length === 1 ? '' : 's'}, ${result.timeMs} ms).`);
        designer.reset(result.definition ?? current.request.definition);
        emit('saved', { database: props.location.database, schema: props.location.schema, table });
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        const details = apiError?.details.details as SchemaFailureDetails | undefined;

        if (apiError && apiError.status === 422 && details && Array.isArray(details.applied)) {
            review.value = null;
            failure.value = { message: apiError.message, applied: details.applied, failedIndex: details.failedIndex, total: current.plan.statements.length };

            if (details.applied.length > 0) {
                // Part of the plan took effect (MySQL): the live table changed.
                emit('reload');
            }
        } else {
            handle(caught);
        }
    } finally {
        applying.value = false;
    }
}

function revert(): void {
    designer.reset(props.definition);
    showProblems.value = false;
    error.value = null;
}

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (designer.dirty.value) {
        event.preventDefault();
    }
}

function onKeydown(event: KeyboardEvent): void {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault();

        if (!review.value) {
            void preview('apply');
        }
    }
}

defineExpose({ dirty: designer.dirty });

onMounted(() => {
    workspace.setCloseGuard(props.tabId, () =>
        designer.dirty.value ? `“${designer.model.name || 'New table'}” has unsaved structure changes. Close it and discard them?` : null,
    );
    window.addEventListener('beforeunload', onBeforeUnload);
});

onBeforeUnmount(() => {
    workspace.setCloseGuard(props.tabId, null);
    window.removeEventListener('beforeunload', onBeforeUnload);
});
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col" data-testid="table-designer" @keydown="onKeydown">
        <div class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5 text-[12px]">
            <label class="flex items-center gap-1.5">
                <span class="text-fg-muted">Name</span>
                <input
                    v-model="designer.model.name"
                    class="h-6 w-56 rounded border border-line bg-surface px-1.5 text-[12.5px] font-medium"
                    data-testid="table-name"
                    aria-label="Table name"
                    :placeholder="creating ? 'new_table' : ''"
                />
            </label>
            <span v-if="designer.dirty.value" class="text-accent">Unsaved changes</span>
            <div class="ml-auto flex items-center gap-1.5">
                <button
                    type="button"
                    class="flex h-6 items-center gap-1.5 rounded px-2 hover:bg-hover disabled:opacity-40"
                    data-testid="designer-revert"
                    :disabled="!designer.dirty.value || applying"
                    title="Discard the unsaved changes"
                    @click="revert"
                >
                    <Undo2 class="size-3.5" /> Revert
                </button>
                <button
                    type="button"
                    class="flex h-6 items-center gap-1.5 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                    data-testid="designer-preview"
                    :disabled="previewing || applying"
                    title="Show the SQL these changes would run"
                    @click="preview('preview')"
                >
                    <FileCode2 class="size-3.5" /> Preview SQL
                </button>
                <button
                    type="button"
                    class="flex h-6 items-center gap-1.5 rounded bg-accent px-2.5 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    data-testid="designer-save"
                    :disabled="previewing || applying || (!designer.dirty.value && !creating)"
                    title="Review and apply the changes (Ctrl+S)"
                    @click="preview('apply')"
                >
                    <LoaderCircle v-if="previewing" class="size-3.5 animate-spin" />
                    <Save v-else class="size-3.5" />
                    {{ creating ? 'Create Table' : 'Save' }}
                </button>
            </div>
        </div>

        <div v-if="stale" class="flex shrink-0 items-center gap-2 border-b border-line bg-warning/10 px-4 py-2 text-[12px]" role="alert" data-testid="stale-banner">
            <TriangleAlert class="size-3.5 shrink-0 text-warning" />
            <span>{{ stale }} Your edits are kept until you reload.</span>
            <button type="button" class="ml-auto flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover" data-testid="stale-reload" @click="emit('reload')">
                <RefreshCw class="size-3" /> Reload
            </button>
        </div>
        <div v-if="failure" class="shrink-0 border-b border-line bg-danger/10 px-4 py-2 text-[12px]" role="alert" data-testid="apply-failure">
            <p class="font-medium text-danger">
                <template v-if="failure.failedIndex !== null">Statement {{ failure.failedIndex + 1 }} of {{ failure.total }} failed: </template>{{ failure.message }}
            </p>
            <template v-if="failure.applied.length > 0">
                <p class="mt-1 text-fg-muted">These statements were applied before the failure and stay applied:</p>
                <pre class="mt-0.5 font-mono text-[11.5px] whitespace-pre-wrap">{{ failure.applied.join(';\n') }};</pre>
            </template>
            <p v-else class="mt-0.5 text-fg-muted">Nothing was changed.</p>
        </div>
        <div v-if="error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-4 py-2 text-[12px]" role="alert" data-testid="designer-error">
            <TriangleAlert class="size-3.5 shrink-0 text-danger" />
            <span>{{ error }}</span>
        </div>
        <ul
            v-if="showProblems && designer.problems.value.length > 0"
            class="shrink-0 space-y-0.5 border-b border-line bg-warning/10 px-4 py-2 text-[12px]"
            role="alert"
            data-testid="designer-problems"
        >
            <li v-for="problem in designer.problems.value" :key="problem">{{ problem }}</li>
        </ul>

        <nav class="flex shrink-0 gap-0.5 border-b border-line px-3" role="tablist" aria-label="Designer sections">
            <button
                v-for="item in sections"
                :key="item.id"
                type="button"
                role="tab"
                :aria-selected="section === item.id"
                class="-mb-px border-b-2 px-2.5 py-1.5 text-[12px]"
                :class="section === item.id ? 'border-accent font-medium text-fg' : 'border-transparent text-fg-muted hover:text-fg'"
                :data-section="item.id"
                @click="section = item.id"
            >
                {{ item.label }} <span v-if="item.count !== null" class="ml-0.5 text-[11px] opacity-60">{{ item.count }}</span>
            </button>
        </nav>

        <ColumnsEditor v-if="section === 'columns'" :designer="designer" :info="info" :original="definition" />
        <IndexesEditor v-else-if="section === 'indexes'" :designer="designer" :info="info" />
        <ForeignKeysEditor v-else-if="section === 'foreignKeys'" :designer="designer" :info="info" :supports-schemas="location.schema !== null" />
        <TableOptionsEditor v-else :designer="designer" :info="info" :referenced-by="referencedBy ?? []" />

        <SchemaReviewDialog
            v-if="review"
            :plan="review.plan"
            :mode="review.mode"
            :applying="applying"
            @close="review = null"
            @confirm="apply"
        />
    </div>
</template>
