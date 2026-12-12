<script setup lang="ts">
import { FileCode2, LoaderCircle, Play, RefreshCw, Save, TriangleAlert, Undo2 } from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import SchemaReviewDialog from '@/components/designer/SchemaReviewDialog.vue';
import RoutineRunPanel from '@/components/objects/RoutineRunPanel.vue';
import { useObjectEditor } from '@/composables/useObjectEditor';
import { useTheme } from '@/composables/useTheme';
import { languageFor } from '@/editor/sqlAnalysis';
import { DARK_THEME, LIGHT_THEME, loadMonaco } from '@/editor/useMonaco';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ObjectEditorInfo, ObjectLocation, ObjectPlan, ObjectSaveFailure, RoutineParameter } from '@/types/objects';

type Editor = import('@/editor/monaco').editor.IStandaloneCodeEditor;

/**
 * The object editor: a view, materialized view, procedure, function or trigger as its
 * CREATE statement. Save previews the statements the server will run, then applies
 * exactly that plan. An object changed by someone else since it was loaded is refused
 * (stale banner) instead of being overwritten. `location.name` is null for a new object.
 */
const props = defineProps<{
    tabId: string;
    location: ObjectLocation;
    engine: string;
    /** schema.modify: without it the editor is read-only. */
    canModify: boolean;
    /** sql.execute: running a routine. */
    canExecute: boolean;
    definition: string;
    version: string | null;
    info: ObjectEditorInfo;
    parameters: RoutineParameter[] | null;
}>();

const emit = defineEmits<{ saved: [location: ObjectLocation]; reload: [] }>();

const workspace = useWorkspaceStore();
const messages = useMessagesStore();
const theme = useTheme();
const editorState = useObjectEditor(props.definition, props.version);

const host = ref<HTMLElement | null>(null);
const editor = shallowRef<Editor | null>(null);
const editorError = ref<string | null>(null);
const review = ref<{ plan: ObjectPlan; mode: 'preview' | 'apply'; statement: string } | null>(null);
const previewing = ref(false);
const applying = ref(false);
const stale = ref<string | null>(null);
const failure = ref<{ message: string; applied: string[]; failedIndex: number | null; total: number; restored: boolean | null } | null>(null);
const error = ref<string | null>(null);
/** Set when a failed save dropped the object and it could not be restored: the next save creates it. */
const lost = ref<{ original: string | null } | null>(null);
/** The run panel (routines, with sql.execute). */
const showRun = ref(false);

const creating = computed(() => props.location.name === null || lost.value !== null);
const target = computed<ObjectLocation>(() => (lost.value ? { ...props.location, name: null, lookupName: null } : props.location));
const isRoutine = computed(() => props.location.kind === 'procedure' || props.location.kind === 'function');
const busy = computed(() => previewing.value || applying.value);

/** Put text in Monaco without it counting as the user's edit twice. */
function setEditorText(text: string): void {
    if (editor.value && editor.value.getValue() !== text) {
        editor.value.setValue(text);
    }
}

// A new definition from the server (reload, saved): start again from it.
watch(
    () => [props.definition, props.version] as const,
    ([definition, version]) => {
        editorState.reset(definition, version);
        setEditorText(definition);
        stale.value = null;
        lost.value = null;
    },
);

watch(
    () => props.canModify,
    (canModify) => editor.value?.updateOptions({ readOnly: !canModify }),
);

watch(theme.resolved, async (resolved) => {
    (await loadMonaco()).editor.setTheme(resolved === 'dark' ? DARK_THEME : LIGHT_THEME);
});

function handle(caught: unknown): void {
    const apiError = caught instanceof ApiError ? caught : null;

    if (apiError?.code === 'schema_stale') {
        stale.value = apiError.message;
        review.value = null;
    } else if (apiError?.code === 'preview_mismatch') {
        review.value = null;
        error.value = `${apiError.message} Preview the statement again.`;
    } else if (apiError?.code === 'validation_failed') {
        error.value = Object.values(apiError.fieldErrors).flat()[0] ?? apiError.message;
    } else {
        error.value = apiError?.message ?? 'The request failed.';
    }
}

async function preview(mode: 'preview' | 'apply'): Promise<void> {
    if (!props.canModify || busy.value) {
        return;
    }

    error.value = null;
    failure.value = null;
    previewing.value = true;
    const statement = editorState.text.value;

    try {
        const plan = await objectApi.preview(target.value, statement, editorState.version.value);
        review.value = { plan, mode, statement };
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
        const saved = await objectApi.apply(target.value, current.statement, editorState.version.value, current.plan.planHash);
        review.value = null;
        lost.value = null;
        const count = saved.result.applied.length;
        messages.push('success', `Saved “${saved.object.name}” (${count} statement${count === 1 ? '' : 's'}, ${saved.result.timeMs} ms).`);
        editorState.reset(saved.definition ?? current.statement, saved.version);
        emit('saved', {
            connectionId: props.location.connectionId,
            database: saved.object.database,
            schema: saved.object.schema,
            kind: saved.object.kind,
            name: saved.object.name,
            table: saved.object.table,
            lookupName: saved.object.lookupName ?? saved.object.name,
        });
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        const details = apiError?.details.details as ObjectSaveFailure | undefined;

        if (apiError && apiError.status === 422 && details && Array.isArray(details.applied)) {
            review.value = null;
            failure.value = {
                message: apiError.message,
                applied: details.applied,
                failedIndex: details.failedIndex,
                total: current.plan.statements.length,
                restored: details.restored ?? null,
            };

            if (details.restored === false) {
                lost.value = { original: details.original ?? null };
                editorState.version.value = null;
            }
        } else {
            handle(caught);
        }
    } finally {
        applying.value = false;
    }
}

function revert(): void {
    editorState.reset(props.definition, editorState.version.value);
    setEditorText(props.definition);
    error.value = null;
    failure.value = null;
}

/** Starts again from the server's definition (the tab loaded it just now). */
function discard(): void {
    editorState.reset(props.definition, props.version);
    setEditorText(props.definition);
    error.value = null;
    failure.value = null;
    stale.value = null;
    lost.value = null;
}

function loadOriginal(): void {
    const original = lost.value?.original;

    if (original) {
        editorState.text.value = original;
        setEditorText(original);
    }
}

function closeWarning(): string | null {
    const name = props.location.name ?? 'New object';

    if (lost.value) {
        return `“${name}” no longer exists on the server: this tab holds its definition. Close it anyway?`;
    }

    return editorState.dirty.value ? `“${name}” has unsaved changes. Close it and discard them?` : null;
}

const unsaved = computed(() => editorState.dirty.value || lost.value !== null);

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (unsaved.value) {
        event.preventDefault();
    }
}

async function mountEditor(): Promise<void> {
    let monaco: Awaited<ReturnType<typeof loadMonaco>>;

    try {
        monaco = await loadMonaco();
    } catch {
        editorError.value = 'The SQL editor could not be loaded. Reload the page to try again.';

        return;
    }

    await nextTick();

    if (!host.value) {
        return;
    }

    // A plain SQL editor: no run-statement keybindings, no completion source.
    const instance = monaco.editor.create(host.value, {
        value: editorState.text.value,
        language: languageFor(props.engine),
        theme: theme.resolved.value === 'dark' ? DARK_THEME : LIGHT_THEME,
        readOnly: !props.canModify,
        automaticLayout: true,
        minimap: { enabled: false },
        fontSize: 13,
        fontFamily: "'JetBrains Mono', 'Cascadia Code', Consolas, 'SF Mono', Menlo, monospace",
        lineNumbersMinChars: 3,
        scrollBeyondLastLine: false,
        tabSize: 4,
        fixedOverflowWidgets: true,
        wordBasedSuggestions: 'off',
        padding: { top: 6 },
    });

    instance.onDidChangeModelContent(() => {
        editorState.text.value = instance.getValue();
    });
    instance.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, () => void preview('apply'));
    editor.value = instance;
}

function onKeydown(event: KeyboardEvent): void {
    // Ctrl+S outside Monaco (toolbar, banners); inside, Monaco's command handles it.
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault();

        if (!review.value) {
            void preview('apply');
        }
    }
}

defineExpose({ dirty: unsaved, discard });

onMounted(() => {
    workspace.setCloseGuard(props.tabId, closeWarning);
    window.addEventListener('beforeunload', onBeforeUnload);
    void mountEditor();
});

onBeforeUnmount(() => {
    workspace.setCloseGuard(props.tabId, null);
    window.removeEventListener('beforeunload', onBeforeUnload);
    editor.value?.dispose();
});
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col" data-testid="object-editor" @keydown="onKeydown">
        <div class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5 text-[12px]">
            <span v-if="!canModify" class="text-fg-muted">Read-only: changing objects needs the Modify Schema permission.</span>
            <span v-else-if="editorState.dirty.value" class="text-accent">Unsaved changes</span>
            <div class="ml-auto flex items-center gap-1.5">
                <button
                    v-if="isRoutine && canExecute && !creating"
                    type="button"
                    class="flex h-6 items-center gap-1.5 rounded border border-line px-2 hover:bg-hover"
                    :class="showRun ? 'bg-selected' : ''"
                    data-testid="object-run-toggle"
                    title="Run the saved routine with arguments"
                    :aria-pressed="showRun"
                    @click="showRun = !showRun"
                >
                    <Play class="size-3.5" /> Run…
                </button>
                <template v-if="canModify">
                    <button
                        type="button"
                        class="flex h-6 items-center gap-1.5 rounded px-2 hover:bg-hover disabled:opacity-40"
                        data-testid="object-revert"
                        :disabled="!editorState.dirty.value || applying"
                        title="Discard the unsaved changes"
                        @click="revert"
                    >
                        <Undo2 class="size-3.5" /> Revert
                    </button>
                    <button
                        type="button"
                        class="flex h-6 items-center gap-1.5 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                        data-testid="object-preview"
                        :disabled="busy"
                        title="Show the statements a save would run"
                        @click="preview('preview')"
                    >
                        <FileCode2 class="size-3.5" /> Preview SQL
                    </button>
                    <button
                        type="button"
                        class="flex h-6 items-center gap-1.5 rounded bg-accent px-2.5 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                        data-testid="object-save"
                        :disabled="busy || (!editorState.dirty.value && !creating)"
                        title="Review and save (Ctrl+S)"
                        @click="preview('apply')"
                    >
                        <LoaderCircle v-if="previewing" class="size-3.5 animate-spin" />
                        <Save v-else class="size-3.5" />
                        {{ creating ? 'Create' : 'Save' }}
                    </button>
                </template>
            </div>
        </div>

        <div v-if="stale" class="flex shrink-0 items-center gap-2 border-b border-line bg-warning/10 px-4 py-2 text-[12px]" role="alert" data-testid="object-stale">
            <TriangleAlert class="size-3.5 shrink-0 text-warning" />
            <span>{{ stale }} Your edits are kept until you reload.</span>
            <button
                type="button"
                class="ml-auto flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover"
                data-testid="object-stale-reload"
                @click="emit('reload')"
            >
                <RefreshCw class="size-3" /> Reload
            </button>
        </div>
        <div v-if="failure" class="shrink-0 border-b border-line bg-danger/10 px-4 py-2 text-[12px]" role="alert" data-testid="object-failure">
            <p class="font-medium text-danger">
                <template v-if="failure.failedIndex !== null">Statement {{ failure.failedIndex + 1 }} of {{ failure.total }} failed: </template>{{ failure.message }}
            </p>
            <p v-if="failure.restored === true" class="mt-0.5">The original was restored.</p>
            <p v-else-if="failure.restored === false" class="mt-0.5 font-medium text-danger">
                Restoring the original failed: the object no longer exists. Create it again from your statement, or from the original.
                <button
                    v-if="lost?.original"
                    type="button"
                    class="ml-1 rounded border border-line px-2 py-0.5 font-normal text-fg hover:bg-hover"
                    data-testid="object-load-original"
                    @click="loadOriginal"
                >
                    Load the original
                </button>
            </p>
            <p v-else-if="failure.applied.length === 0" class="mt-0.5 text-fg-muted">Nothing was changed.</p>
            <p v-else class="mt-0.5 text-fg-muted">Some statements were applied before the failure. Reload to see the object as it is now.</p>
        </div>
        <div v-if="error" class="flex shrink-0 items-start gap-2 border-b border-line bg-danger/10 px-4 py-2 text-[12px]" role="alert" data-testid="object-error">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" />
            <span class="whitespace-pre-wrap">{{ error }}</span>
        </div>

        <p v-if="editorError" class="px-6 py-10 text-center text-[12.5px] text-danger" role="alert">{{ editorError }}</p>
        <div v-else ref="host" class="min-h-0 flex-1" data-testid="object-sql" />
        <RoutineRunPanel v-if="showRun && isRoutine && !creating" :location="location" :parameters="parameters" />

        <SchemaReviewDialog
            v-if="review"
            :plan="review.plan"
            :mode="review.mode"
            :applying="applying"
            :title="review.mode === 'apply' ? (creating ? 'Create this object?' : 'Save these changes?') : 'SQL preview'"
            @close="review = null"
            @confirm="apply"
        />
    </div>
</template>
