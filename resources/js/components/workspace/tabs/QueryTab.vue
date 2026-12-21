<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import {
    History,
    ListEnd,
    LoaderCircle,
    Lock,
    Play,
    Save,
    Sparkles,
    Square,
    TextCursorInput,
    TriangleAlert,
} from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import QueryResults from '@/components/editor/QueryResults.vue';
import QuerySidePanel from '@/components/editor/QuerySidePanel.vue';
import { useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { queryParams, useQueryTabs } from '@/composables/useQueryTabs';
import { useResizable } from '@/composables/useResizable';
import { useTheme } from '@/composables/useTheme';
import { errorLineInStatement, formatterLanguage, languageFor } from '@/editor/sqlAnalysis';
import { attachCompletionSource, DARK_THEME, LIGHT_THEME, loadMonaco, type Monaco } from '@/editor/useMonaco';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { queryApi } from '@/services/query';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ColumnMeta, DatabaseMeta, ObjectMeta } from '@/types/explorer';
import type { QueryRun, RunScript, SavedQuery, StatementResult } from '@/types/query';
import type { WorkspaceTab } from '@/types/workspace';
import { loadDraft, pruneDrafts, removeDraft, saveDraft } from '@/utils/queryDrafts';
import { exportsQueryResults } from '@/utils/engines';
import type { DatabaseEngine } from '@/types';

type Editor = import('@/editor/monaco').editor.IStandaloneCodeEditor;

const props = defineProps<{ tab: WorkspaceTab }>();

const page = usePage();
const workspace = useWorkspaceStore();
const connections = useConnectionsStore();
const messages = useMessagesStore();
const theme = useTheme();
const { openQuery } = useQueryTabs();

const params = computed(() => queryParams(props.tab.params));
const connectionId = computed(() => params.value.connectionId);
const database = computed(() => params.value.database);
const profile = computed(() => (connectionId.value !== null ? connections.byId(connectionId.value) : undefined));
const connected = computed(() => profile.value?.state.status === 'connected');

// Phase 9A: the connection's own permissions (a read share runs SQL read-only).
const connectionPermissions = useConnectionPermissions(connectionId);
const permissions = connectionPermissions.permissions;
/** Without records.modify and schema.modify the server runs statements read-only. */
const readOnly = computed(() => !permissions.value.includes('records.modify') && !permissions.value.includes('schema.modify'));
const limits = computed(() => page.props.editor);

/* ----- Editor ----- */

const host = ref<HTMLDivElement | null>(null);
const editor = shallowRef<Editor | null>(null);
let monaco: Monaco | null = null;
let detachCompletion: (() => void) | null = null;
const editorError = ref<string | null>(null);
const dirty = ref(false);
let draftTimer: number | undefined;

/** Write the pending draft now (on a timer while typing; at once before the page unloads). */
function flushDraft(): void {
    window.clearTimeout(draftTimer);
    draftTimer = undefined;

    if (editor.value && workspace.tabs.some((tab) => tab.id === props.tab.id)) {
        saveDraft(workspace.owner, props.tab.id, editor.value.getValue());
    }
}

window.addEventListener('pagehide', flushDraft);

const { isActive } = useLoadWhenActive(() => props.tab, mountEditor);

async function mountEditor(): Promise<void> {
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

    const instance = monaco.editor.create(host.value, {
        value: loadDraft(workspace.owner, props.tab.id) ?? '',
        language: languageFor(profile.value?.type),
        theme: theme.resolved.value === 'dark' ? DARK_THEME : LIGHT_THEME,
        automaticLayout: true,
        minimap: { enabled: false },
        fontSize: 13,
        fontFamily: "'JetBrains Mono', 'Cascadia Code', Consolas, 'SF Mono', Menlo, monospace",
        lineNumbersMinChars: 3,
        scrollBeyondLastLine: false,
        renderLineHighlight: 'line',
        tabSize: 4,
        fixedOverflowWidgets: true,
        wordBasedSuggestions: 'off',
        suggest: { showWords: false },
        padding: { top: 6 },
    });

    editor.value = instance;
    attachSource();

    const { KeyCode, KeyMod } = monaco;
    instance.addAction({
        id: 'dbstudio.run',
        label: 'Run Script (or Selection)',
        keybindings: [KeyMod.CtrlCmd | KeyCode.Enter, KeyCode.F5],
        run: () => void run('script'),
    });
    instance.addAction({
        id: 'dbstudio.run-current',
        label: 'Run Current Statement',
        keybindings: [KeyMod.CtrlCmd | KeyMod.Shift | KeyCode.Enter],
        run: () => void run('current'),
    });
    instance.addAction({
        id: 'dbstudio.stop',
        label: 'Stop Query',
        keybindings: [KeyMod.CtrlCmd | KeyMod.Shift | KeyCode.KeyC],
        run: () => void stop(),
    });
    instance.addAction({
        id: 'dbstudio.format',
        label: 'Format SQL',
        keybindings: [KeyMod.CtrlCmd | KeyMod.Shift | KeyCode.KeyF],
        run: () => void format(),
    });
    instance.addAction({
        id: 'dbstudio.save',
        label: 'Save Script',
        keybindings: [KeyMod.CtrlCmd | KeyCode.KeyS],
        run: () => save(),
    });

    instance.onDidChangeModelContent(() => {
        dirty.value = true;
        window.clearTimeout(draftTimer);
        draftTimer = window.setTimeout(flushDraft, 400);
    });

    pruneDrafts(
        workspace.owner,
        workspace.tabs.filter((tab) => tab.kind === 'query').map((tab) => tab.id),
    );

    instance.focus();
}

watch(isActive, async (active) => {
    if (active) {
        await nextTick();
        editor.value?.layout();
        editor.value?.focus();
    }
});

watch(theme.resolved, (resolved) => monaco?.editor.setTheme(resolved === 'dark' ? DARK_THEME : LIGHT_THEME));

watch(
    () => profile.value?.type,
    (engine) => {
        const model = editor.value?.getModel();

        if (monaco && model) {
            monaco.editor.setModelLanguage(model, languageFor(engine));
        }
    },
);

onBeforeUnmount(() => {
    window.removeEventListener('pagehide', flushDraft);
    // Still open (the page is going away): keep the latest text. Closed: flushDraft skips it.
    flushDraft();
    detachCompletion?.();
    editor.value?.dispose();
    window.clearInterval(timer);

    // Closed (not just unmounted with the page): its draft is no longer needed.
    if (!workspace.tabs.some((tab) => tab.id === props.tab.id)) {
        removeDraft(workspace.owner, props.tab.id);
    }
});

/* ----- Autocomplete metadata (cached per connection + database) ----- */

let tablesCache: { key: string; promise: Promise<ObjectMeta[]> } | null = null;
const columnsCache = new Map<string, Promise<ColumnMeta[]>>();

function attachSource(): void {
    detachCompletion?.();
    detachCompletion = null;
    tablesCache = null;
    columnsCache.clear();

    const model = editor.value?.getModel();
    const id = connectionId.value;
    const db = database.value ?? profile.value?.database ?? null;

    if (!model || id === null || !profile.value) {
        return;
    }

    const engine = profile.value.type;
    const key = `${id}|${db ?? ''}`;

    detachCompletion = attachCompletionSource(model, {
        engine,
        tables: () => {
            if (db === null || profile.value?.state.status !== 'connected') {
                return Promise.resolve([]);
            }

            if (tablesCache?.key !== key) {
                const promise = explorerApi.objects(id, db, null).catch((caught: unknown) => {
                    tablesCache = null;
                    throw caught;
                });
                tablesCache = { key, promise };
            }

            return tablesCache.promise;
        },
        columns: (schema, table) => {
            if (db === null) {
                return Promise.resolve([]);
            }

            const columnKey = `${schema ?? ''}.${table}`;
            let promise = columnsCache.get(columnKey);

            if (!promise) {
                promise = explorerApi.structure(id, db, schema, table).then((structure) => structure.columns);
                promise.catch(() => columnsCache.delete(columnKey));
                columnsCache.set(columnKey, promise);
            }

            return promise;
        },
    });
}

watch([connectionId, database, () => profile.value?.state.status], attachSource);

/* ----- Connection and database pickers ----- */

const databases = ref<DatabaseMeta[]>([]);
const loadingDatabases = ref(false);
let databasesLoadedAt = 0;

async function loadDatabases(refresh = false): Promise<void> {
    const id = connectionId.value;

    if (!refresh) {
        databases.value = [];
    }

    if (id === null || !connected.value) {
        return;
    }

    loadingDatabases.value = true;
    databasesLoadedAt = Date.now();

    try {
        databases.value = await explorerApi.databases(id, refresh);
    } catch {
        // The picker still offers the current database.
    } finally {
        loadingDatabases.value = false;
    }
}

watch([connectionId, connected], () => void loadDatabases(), { immediate: true });

/** Opening the picker re-reads the list (scripts may have created or dropped databases). */
function refreshDatabases(): void {
    if (Date.now() - databasesLoadedAt > 5000) {
        void loadDatabases(true);
    }
}

const databaseOptions = computed(() => {
    const names = databases.value.map((entry) => entry.name);
    const current = database.value ?? profile.value?.database ?? null;

    return current !== null && !names.includes(current) ? [current, ...names] : names;
});

function setConnection(value: string): void {
    const id = value === '' ? null : Number(value);
    workspace.updateParams(props.tab.id, { connectionId: id, database: id !== null ? (connections.byId(id)?.database ?? null) : null });
}

function setDatabase(value: string): void {
    workspace.updateParams(props.tab.id, { database: value === '' ? null : value });
}

async function connect(): Promise<boolean> {
    return profile.value ? await connections.connect(profile.value.id) : false;
}

/* ----- Run, stop, timer ----- */

const maxRowsKey = 'dbstudio.query.maxRows';
const storedMaxRows = Number(localStorage.getItem(maxRowsKey));
const maxRows = ref(
    Number.isInteger(storedMaxRows) && storedMaxRows > 0 ? Math.min(storedMaxRows, limits.value.hardMaxRows) : limits.value.defaultMaxRows,
);
const rowLimitOptions = computed(() =>
    [...new Set([100, 500, 1000, 5000, 10000, 50000, limits.value.defaultMaxRows, maxRows.value])]
        .filter((value) => value <= limits.value.hardMaxRows)
        .sort((a, b) => a - b),
);
watch(maxRows, (value) => localStorage.setItem(maxRowsKey, String(value)));

const stopOnError = ref(true);
const running = ref<{ runId: string; startedAt: number; connectionId: number } | null>(null);
const stopping = ref(false);
const elapsedMs = ref(0);
let timer: number | undefined;

const lastRun = ref<QueryRun | null>(null);
/** The text lastRun ran; the editor may have changed since. */
const lastScript = shallowRef<RunScript | null>(null);
const enginePage = usePage<{ engines?: DatabaseEngine[] }>();
/** The script the full result is exported from, where the engine can run it read-only. */
const exportScript = computed(() => (exportsQueryResults(enginePage.props.engines ?? [], profile.value?.type) ? lastScript.value : null));
const requestError = ref<{ code: string; message: string } | null>(null);
/** Where the text sent to the server started in the editor (a selection may start mid-document). */
let runOrigin = { line: 1, column: 1 };

/** A UUID v4 (randomUUID needs a secure context; getRandomValues does not). */
function newRunId(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6]! & 0x0f) | 0x40;
    bytes[8] = (bytes[8]! & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

async function run(mode: 'script' | 'current'): Promise<void> {
    const instance = editor.value;
    const model = instance?.getModel();

    if (!instance || !model || running.value) {
        return;
    }

    if (!profile.value) {
        messages.push('warning', 'Choose a connection for this query tab first.');

        return;
    }

    if (!connected.value && !(await connect())) {
        return;
    }

    let sql = model.getValue();
    let cursor: { line: number; column: number } | undefined;
    runOrigin = { line: 1, column: 1 };
    const selection = instance.getSelection();

    if (mode === 'script' && selection && !selection.isEmpty()) {
        sql = model.getValueInRange(selection);
        runOrigin = { line: selection.startLineNumber, column: selection.startColumn };
    } else if (mode === 'current') {
        const position = instance.getPosition();
        cursor = { line: position?.lineNumber ?? 1, column: position?.column ?? 1 };
    }

    if (sql.trim() === '') {
        messages.push('info', 'There is no SQL to run.');

        return;
    }

    if (new TextEncoder().encode(sql).length > limits.value.maxScriptBytes) {
        requestError.value = {
            code: 'script_too_large',
            message: `The script is larger than the ${Math.round(limits.value.maxScriptBytes / 1024)} KB limit. Run part of it (select it first).`,
        };
        lastRun.value = null;

        return;
    }

    const id = profile.value.id;
    const runId = newRunId();
    const script: RunScript = { connectionId: id, database: database.value, sql };
    running.value = { runId, startedAt: performance.now(), connectionId: id };
    elapsedMs.value = 0;
    timer = window.setInterval(() => {
        if (running.value) {
            elapsedMs.value = performance.now() - running.value.startedAt;
        }
    }, 100);
    requestError.value = null;
    clearMarkers();

    try {
        const result = await queryApi.run(id, {
            runId,
            sql,
            database: script.database,
            maxRows: maxRows.value,
            stopOnError: stopOnError.value,
            cursor,
        });

        lastScript.value = script;
        lastRun.value = result;
        markErrors(result);
        reportRun(result);
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        const fieldMessage = apiError ? Object.values(apiError.fieldErrors)[0]?.[0] : undefined;
        requestError.value = {
            code: apiError?.code ?? 'unexpected',
            message: fieldMessage ?? apiError?.message ?? 'The query could not be run.',
        };
        lastRun.value = null;

        if (apiError?.code === 'not_connected' || apiError?.code === 'connection_failed') {
            await connections.refreshOne(id);
        }
    } finally {
        running.value = null;
        stopping.value = false;
        window.clearInterval(timer);
    }
}

async function stop(): Promise<void> {
    const current = running.value;

    if (!current || stopping.value) {
        return;
    }

    stopping.value = true;

    try {
        const interrupted = await queryApi.cancel(current.connectionId, current.runId);
        messages.push('info', interrupted ? 'Stop requested: the running statement was interrupted.' : 'Stop requested: no further statements will run.');
    } catch (caught) {
        stopping.value = false;
        // The run may have finished meanwhile (run_not_found): nothing to stop.
        if (!(caught instanceof ApiError && caught.code === 'run_not_found')) {
            messages.push('error', caught instanceof ApiError ? caught.message : 'Could not stop the query.');
        }
    }
}

function reportRun(result: QueryRun): void {
    const failed = result.statements.filter((statement) => statement.status === 'failed').length;
    const where = `${profile.value?.name ?? ''}${result.database ? ` · ${result.database}` : ''}`;

    if (result.cancelled) {
        messages.push('warning', `Query cancelled (${where}).`);
    } else if (failed > 0) {
        messages.push('error', `Query finished with ${failed} error${failed === 1 ? '' : 's'} (${where}).`);
    }

    if (result.transactionRolledBack) {
        messages.push('warning', 'The script left a transaction open: it was rolled back. End transactions with COMMIT in the same run.');
    }
}

/* ----- Error markers ----- */

function toEditor(line: number, column: number): { line: number; column: number } {
    return line === 1
        ? { line: runOrigin.line, column: runOrigin.column + column - 1 }
        : { line: runOrigin.line + line - 1, column };
}

function clearMarkers(): void {
    const model = editor.value?.getModel();

    if (monaco && model) {
        monaco.editor.setModelMarkers(model, 'dbstudio', []);
    }
}

function markErrors(result: QueryRun): void {
    const model = editor.value?.getModel();

    if (!monaco || !model) {
        return;
    }

    const markers = result.statements
        .filter((statement) => statement.status === 'failed' && statement.error)
        .map((statement) => {
            const start = toEditor(statement.range.startLine, statement.range.startColumn);
            const end = toEditor(statement.range.endLine, statement.range.endColumn);
            const line = errorLineInStatement(statement.error!.message);
            const pointed = line !== null ? Math.min(start.line + line - 1, end.line) : null;

            return {
                severity: monaco!.MarkerSeverity.Error,
                message: statement.error!.message,
                source: statement.error!.sqlState ? `SQLSTATE ${statement.error!.sqlState}` : undefined,
                startLineNumber: pointed ?? start.line,
                startColumn: pointed !== null && pointed !== start.line ? 1 : start.column,
                endLineNumber: pointed ?? end.line,
                endColumn: pointed !== null && pointed !== end.line ? model.getLineMaxColumn(pointed) : end.column,
            };
        });

    monaco.editor.setModelMarkers(model, 'dbstudio', markers);

    if (markers[0]) {
        editor.value?.revealLineInCenterIfOutsideViewport(markers[0].startLineNumber);
    }
}

function reveal(statement: StatementResult): void {
    const instance = editor.value;

    if (!instance || !monaco) {
        return;
    }

    const start = toEditor(statement.range.startLine, statement.range.startColumn);
    const end = toEditor(statement.range.endLine, statement.range.endColumn);
    instance.setSelection(new monaco.Selection(start.line, start.column, end.line, end.column));
    instance.revealRangeInCenterIfOutsideViewport(new monaco.Range(start.line, start.column, end.line, end.column));
    instance.focus();
}

/* ----- Format ----- */

async function format(): Promise<void> {
    const instance = editor.value;
    const model = instance?.getModel();

    if (!instance || !model || !monaco) {
        return;
    }

    const selection = instance.getSelection();
    const range = selection && !selection.isEmpty() ? selection : model.getFullModelRange();
    const text = model.getValueInRange(range);

    if (text.trim() === '') {
        return;
    }

    try {
        const { format: formatSql } = await import('sql-formatter');
        const formatted = formatSql(text, {
            language: formatterLanguage(profile.value?.type),
            keywordCase: 'upper',
            tabWidth: 4,
            linesBetweenQueries: 1,
        });

        instance.pushUndoStop();
        instance.executeEdits('dbstudio.format', [{ range, text: formatted, forceMoveMarkers: true }]);
        instance.pushUndoStop();
    } catch (caught) {
        messages.push(
            'error',
            `Could not format the SQL: ${caught instanceof Error ? caught.message.split('\n')[0] : 'unsupported syntax'}. Scripts with DELIMITER or engine-specific syntax may need to be formatted in parts.`,
        );
    }
}

/* ----- Save ----- */

const saveDialog = ref<{ name: string; error: string | null; saving: boolean } | null>(null);
const nameInput = ref<HTMLInputElement | null>(null);
const sideRevision = ref(0);

function save(): void {
    if (params.value.savedQueryId !== null) {
        void persist(props.tab.title, params.value.savedQueryId);

        return;
    }

    saveDialog.value = { name: props.tab.title.startsWith('Query ') ? '' : props.tab.title, error: null, saving: false };
    void nextTick(() => nameInput.value?.focus());
}

async function persist(name: string, id: number | null): Promise<void> {
    const sql = editor.value?.getValue() ?? '';

    if (sql.trim() === '') {
        messages.push('info', 'There is nothing to save: the editor is empty.');
        saveDialog.value = null;

        return;
    }

    if (saveDialog.value) {
        saveDialog.value.saving = true;
        saveDialog.value.error = null;
    }

    const payload = { name: name.trim(), sql, connectionId: connectionId.value, database: database.value };

    try {
        const saved = id !== null ? await queryApi.updateSavedQuery(id, payload) : await queryApi.createSavedQuery(payload);
        workspace.updateParams(props.tab.id, { savedQueryId: saved.id });
        workspace.rename(props.tab.id, saved.name);
        dirty.value = false;
        saveDialog.value = null;
        sideRevision.value++;
        messages.push('success', `Saved “${saved.name}”.`);
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        const message = (apiError ? Object.values(apiError.fieldErrors)[0]?.[0] : undefined) ?? apiError?.message ?? 'Could not save the script.';

        if (saveDialog.value) {
            saveDialog.value.error = message;
            saveDialog.value.saving = false;
        } else if (apiError?.status === 404) {
            // The saved script was deleted elsewhere: save it as a new one.
            workspace.updateParams(props.tab.id, { savedQueryId: null });
            save();
        } else {
            messages.push('error', message);
        }
    }
}

/* ----- Side panel (history, saved scripts) ----- */

const sideView = ref<'history' | 'saved' | null>(null);
watch(lastRun, () => sideRevision.value++);

function toggleSide(view: 'history' | 'saved'): void {
    sideView.value = sideView.value === view ? null : view;
}

function insertSql(sql: string): void {
    const instance = editor.value;
    const selection = instance?.getSelection();

    if (!instance || !selection) {
        return;
    }

    instance.pushUndoStop();
    instance.executeEdits('dbstudio.insert', [{ range: selection, text: sql, forceMoveMarkers: true }]);
    instance.pushUndoStop();
    instance.focus();
}

async function openSaved(query: SavedQuery): Promise<void> {
    try {
        const full = await queryApi.savedQuery(query.id);
        openQuery({
            savedQueryId: full.id,
            title: full.name,
            sql: full.sql ?? '',
            connectionId: full.connectionId,
            database: full.database,
        });
    } catch (caught) {
        messages.push('error', caught instanceof ApiError ? caught.message : 'Could not open the saved script.');
    }
}

/* ----- Layout ----- */

const results = useResizable({ storageKey: 'dbstudio.query.resultsHeight', initial: 260, min: 80, max: 900, axis: 'y', invert: true });
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="query-tab">
        <!-- Toolbar -->
        <div class="flex shrink-0 flex-wrap items-center gap-1.5 border-b border-line bg-chrome px-2 py-1.5 text-[12px]">
            <select
                class="h-7 max-w-[200px] rounded border border-line bg-surface px-1.5"
                aria-label="Connection"
                :value="connectionId ?? ''"
                :disabled="running !== null"
                @change="setConnection(($event.target as HTMLSelectElement).value)"
            >
                <option value="">Choose a connection…</option>
                <option v-for="option in connections.sorted" :key="option.id" :value="option.id">{{ option.name }}</option>
            </select>

            <select
                v-if="profile && databaseOptions.length > 0"
                class="h-7 max-w-[180px] rounded border border-line bg-surface px-1.5"
                aria-label="Database"
                :value="database ?? profile.database ?? ''"
                :disabled="running !== null"
                @focus="refreshDatabases"
                @change="setDatabase(($event.target as HTMLSelectElement).value)"
            >
                <option v-if="!profile.database && database === null" value="">Default database</option>
                <option v-for="name in databaseOptions" :key="name" :value="name">{{ name }}</option>
            </select>
            <LoaderCircle v-if="loadingDatabases" class="size-3.5 animate-spin text-fg-muted" />

            <button
                v-if="profile && !connected"
                type="button"
                class="h-7 rounded border border-line bg-surface px-2 hover:bg-hover"
                :disabled="connections.busy[profile.id] !== undefined"
                @click="connect"
            >
                Connect
            </button>

            <span class="mx-1 h-5 w-px bg-line" aria-hidden="true" />

            <button
                type="button"
                class="flex h-7 items-center gap-1.5 rounded bg-accent px-2.5 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                :disabled="running !== null || !editor || !profile"
                title="Run the script, or the selected text (Ctrl+Enter, F5)"
                data-testid="run"
                @click="run('script')"
            >
                <Play class="size-3.5" /> Run
            </button>
            <button
                type="button"
                class="flex h-7 items-center gap-1.5 rounded border border-line bg-surface px-2 hover:bg-hover disabled:opacity-50"
                :disabled="running !== null || !editor || !profile"
                title="Run the statement at the cursor (Ctrl+Shift+Enter)"
                data-testid="run-current"
                @click="run('current')"
            >
                <TextCursorInput class="size-3.5" /> Run Current
            </button>
            <button
                type="button"
                class="flex h-7 items-center gap-1.5 rounded border border-line bg-surface px-2 hover:bg-hover disabled:opacity-50"
                :disabled="running === null || stopping"
                title="Stop the running query (Ctrl+Shift+C)"
                data-testid="stop"
                @click="stop"
            >
                <Square class="size-3.5" :class="running ? 'text-danger' : ''" /> Stop
            </button>

            <span class="mx-1 h-5 w-px bg-line" aria-hidden="true" />

            <button
                type="button"
                class="flex h-7 items-center gap-1.5 rounded px-2 hover:bg-hover disabled:opacity-50"
                :disabled="!editor"
                title="Format the SQL, or the selection (Ctrl+Shift+F)"
                @click="format"
            >
                <Sparkles class="size-3.5" /> Format
            </button>
            <button
                type="button"
                class="flex h-7 items-center gap-1.5 rounded px-2 hover:bg-hover disabled:opacity-50"
                :disabled="!editor"
                :title="params.savedQueryId !== null ? 'Save changes to this script (Ctrl+S)' : 'Save as a script (Ctrl+S)'"
                data-testid="save"
                @click="save"
            >
                <Save class="size-3.5" /> Save<span v-if="dirty && params.savedQueryId !== null" class="text-accent">•</span>
            </button>

            <div class="ml-auto flex items-center gap-2">
                <span
                    v-if="readOnly"
                    class="flex items-center gap-1 rounded bg-surface-3 px-1.5 py-0.5 text-[11px] text-fg-muted"
                    title="Your role cannot modify records or schemas: statements run read-only"
                >
                    <Lock class="size-3" /> Read-only
                </span>
                <label class="flex items-center gap-1 text-fg-muted" title="Stop the script at the first failed statement">
                    <input v-model="stopOnError" type="checkbox" /> Stop on error
                </label>
                <label class="flex items-center gap-1 text-fg-muted" title="Rows returned per result set">
                    <ListEnd class="size-3.5" />
                    <select v-model.number="maxRows" class="h-7 rounded border border-line bg-surface px-1" aria-label="Row limit">
                        <option v-for="value in rowLimitOptions" :key="value" :value="value">{{ value.toLocaleString() }} rows</option>
                    </select>
                </label>
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded px-2 hover:bg-hover"
                    :class="sideView ? 'bg-selected' : ''"
                    title="Query history and saved scripts"
                    :aria-pressed="sideView !== null"
                    data-testid="toggle-history"
                    @click="toggleSide(sideView ?? 'history')"
                >
                    <History class="size-3.5" /> History
                </button>
            </div>
        </div>

        <div class="flex min-h-0 flex-1">
            <div class="flex min-w-0 flex-1 flex-col">
                <!-- Editor -->
                <div class="relative min-h-0 flex-1">
                    <div ref="host" class="absolute inset-0" data-testid="sql-editor" />
                    <div v-if="!editor && !editorError" class="absolute inset-0 flex items-center justify-center gap-2 text-[12.5px] text-fg-muted">
                        <LoaderCircle class="size-4 animate-spin" /> Loading editor…
                    </div>
                    <div v-if="editorError" class="absolute inset-0 flex items-center justify-center gap-2 text-[12.5px] text-danger" role="alert">
                        <TriangleAlert class="size-4" /> {{ editorError }}
                    </div>
                    <p
                        v-if="editor && !profile"
                        class="pointer-events-none absolute right-3 bottom-2 rounded bg-surface-2 px-2 py-1 text-[11.5px] text-fg-muted shadow"
                    >
                        Choose a connection above to run queries.
                    </p>
                </div>

                <!-- Splitter -->
                <div
                    class="h-1 shrink-0 cursor-row-resize border-t border-line bg-chrome hover:bg-accent/40"
                    :class="results.resizing.value ? 'bg-accent/40' : ''"
                    role="separator"
                    aria-orientation="horizontal"
                    aria-label="Resize results"
                    @pointerdown="results.startResize"
                    @dblclick="results.reset"
                />

                <!-- Results -->
                <div class="shrink-0" :style="{ height: `${results.size.value}px` }">
                    <QueryResults
                        :run="lastRun"
                        :request-error="requestError"
                        :running="running !== null"
                        :elapsed-ms="elapsedMs"
                        :export-name="tab.title"
                        :script="exportScript"
                        :engine="profile?.type ?? null"
                        :connection-id="connectionId"
                        @reveal="reveal"
                    />
                </div>
            </div>

            <div v-if="sideView" class="w-[300px] shrink-0">
                <QuerySidePanel
                    v-model:view="sideView"
                    :connection-id="connectionId"
                    :revision="sideRevision"
                    @close="sideView = null"
                    @insert="insertSql"
                    @open-sql="(options) => openQuery(options)"
                    @open-saved="openSaved"
                />
            </div>
        </div>

        <!-- Save dialog -->
        <div
            v-if="saveDialog"
            class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4"
            @keydown.escape="saveDialog = null"
            @mousedown.self="saveDialog = null"
        >
            <form
                role="dialog"
                aria-modal="true"
                aria-labelledby="save-query-title"
                class="w-full max-w-[400px] rounded-md border border-line-strong bg-surface-2 p-4 text-[12.5px] shadow-2xl"
                @submit.prevent="persist(saveDialog.name, null)"
            >
                <h2 id="save-query-title" class="text-[13px] font-semibold">Save script</h2>
                <label class="mt-3 block">
                    <span class="text-fg-muted">Name</span>
                    <input
                        ref="nameInput"
                        v-model="saveDialog.name"
                        type="text"
                        maxlength="150"
                        required
                        class="mt-1 h-8 w-full rounded border border-line bg-surface px-2 outline-none focus:border-focus"
                        data-testid="save-name"
                    />
                </label>
                <p class="mt-1.5 text-[11.5px] text-fg-muted">
                    Saved with this tab’s connection<template v-if="profile"> ({{ profile.name }}<template v-if="database"> · {{ database }}</template>)</template>.
                </p>
                <p v-if="saveDialog.error" class="mt-2 text-danger" role="alert">{{ saveDialog.error }}</p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="saveDialog = null">Cancel</button>
                    <button
                        type="submit"
                        class="h-7 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                        :disabled="saveDialog.saving || saveDialog.name.trim() === ''"
                    >
                        Save
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
