<script setup lang="ts">
import { Ban, CircleCheck, CircleX, Download, FileDown, FileJson, LoaderCircle, Lock, Undo2 } from 'lucide-vue-next';
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import { useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useExportsStore } from '@/stores/exports';
import type { QueryRun, ResultPart, RunScript, StatementResult } from '@/types/query';
import { downloadText, toCsv, toJson } from '@/utils/resultFormat';
import { textInRange } from '@/utils/sqlRange';

const ResultGrid = defineAsyncComponent(() => import('@/components/editor/ResultGrid.vue'));

const props = defineProps<{
    run: QueryRun | null;
    /** Failure of the request itself (validation, connection…), not of a statement. */
    requestError: { code: string; message: string } | null;
    running: boolean;
    elapsedMs: number;
    /** Name used for exported files. */
    exportName: string;
    /** What `run` was made from: the full result is exported by running the statement again. Not given for routines: they would have their effects twice. */
    script?: RunScript | null;
    /** Engine of the connection the run used: Oracle keeps its own commit model. */
    engine?: string | null;
    /** The connection the run used: its share decides whether results may be exported. */
    connectionId?: number | null;
}>();

const emit = defineEmits<{
    /** Select a statement's text in the editor. */
    reveal: [statement: StatementResult];
}>();

const exports = useExportsStore();
const connection = useConnectionPermissions(() => props.connectionId ?? props.script?.connectionId ?? null);
const canExport = computed(() => connection.can('data.export'));

/** A result tab: a statement's first result set ("2"), or a further one of its batch ("2.1"). */
interface ResultTab extends ResultPart {
    key: string;
    part: number;
    statement: StatementResult;
}

const resultSets = computed<ResultTab[]>(() =>
    (props.run?.statements ?? [])
        .filter((statement) => statement.hasResultSet)
        .flatMap((statement) => [
            { key: String(statement.index), part: 0, statement, ...pick(statement) },
            ...statement.moreResults
                .filter((part) => part.columns.length > 0)
                .map((part, position) => ({ key: `${statement.index}.${position + 1}`, part: position + 1, statement, ...pick(part) })),
        ]),
);
const selected = ref<string>('messages');

const current = computed(() => (selected.value === 'messages' ? null : (resultSets.value.find((tab) => tab.key === selected.value) ?? null)));

function pick(part: ResultPart): ResultPart {
    return { columns: part.columns, rows: part.rows, rowCount: part.rowCount, truncated: part.truncated, rowsOmitted: part.rowsOmitted };
}

// A new run shows its first result set; when there is none, or a statement failed, the messages.
watch(
    () => props.run,
    (run) => {
        const failed = run?.statements.some((statement) => statement.status !== 'succeeded') ?? false;
        selected.value = !failed && resultSets.value[0] ? resultSets.value[0].key : 'messages';
    },
);

watch(
    () => props.requestError,
    (error) => {
        if (error) {
            selected.value = 'messages';
        }
    },
);

function formatMs(ms: number): string {
    return ms < 1000 ? `${Math.round(ms)} ms` : `${(ms / 1000).toFixed(2)} s`;
}

function plural(count: number, word: string): string {
    return `${count.toLocaleString()} ${word}${count === 1 ? '' : 's'}`;
}

function firstLine(sql: string): string {
    const line = sql.trim().split(/\r?\n/)[0] ?? '';

    return line.length > 140 ? `${line.slice(0, 140)}…` : line;
}

function outcome(statement: StatementResult): string {
    if (statement.status === 'cancelled') {
        return 'Cancelled';
    }

    if (statement.status === 'failed') {
        return statement.error?.message ?? 'Failed';
    }

    if (statement.hasResultSet) {
        return statement.rowsOmitted
            ? 'Result not sent: the run reached its result limit'
            : `${plural(statement.rowCount, 'row')}${statement.truncated ? ' (limit reached)' : ''}`;
    }

    return statement.affectedRows !== null ? `${plural(statement.affectedRows, 'row')} affected` : 'OK';
}

function exportAs(format: 'csv' | 'json'): void {
    const statement = current.value;

    if (!statement) {
        return;
    }

    const base = `${props.exportName.replace(/[^\w.-]+/g, '_') || 'result'}-${statement.statement.index + 1}${statement.part > 0 ? `-${statement.part + 1}` : ''}`;

    if (format === 'csv') {
        downloadText(`${base}.csv`, toCsv(statement.columns, statement.rows), 'text/csv;charset=utf-8');
    } else {
        downloadText(`${base}.json`, toJson(statement.columns, statement.rows), 'application/json');
    }
}

function exportFull(statement: StatementResult): void {
    const { script, run } = props;

    if (script) {
        // statement.sql is only the start of a long statement.
        exports.openDialog({
            kind: 'query',
            connectionId: script.connectionId,
            database: run?.database ?? script.database,
            sql: textInRange(script.sql, statement.range),
            name: props.exportName,
        });
    }
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col bg-surface" data-testid="query-results">
        <nav class="flex shrink-0 items-center gap-0.5 overflow-x-auto border-b border-line px-2" role="tablist" aria-label="Results">
            <button
                v-for="(tab, position) in resultSets"
                :key="tab.key"
                type="button"
                role="tab"
                :aria-selected="selected === tab.key"
                class="-mb-px shrink-0 border-b-2 px-2.5 py-1.5 text-[12px]"
                :class="selected === tab.key ? 'border-accent font-medium text-fg' : 'border-transparent text-fg-muted hover:text-fg'"
                :title="firstLine(tab.statement.sql)"
                :data-result="tab.key"
                @click="selected = tab.key"
            >
                Result {{ position + 1 }}
                <span class="ml-0.5 text-[11px] opacity-60">{{ tab.rowsOmitted ? '—' : tab.rowCount.toLocaleString() }}</span>
            </button>
            <button
                type="button"
                role="tab"
                :aria-selected="selected === 'messages'"
                class="-mb-px shrink-0 border-b-2 px-2.5 py-1.5 text-[12px]"
                :class="selected === 'messages' ? 'border-accent font-medium text-fg' : 'border-transparent text-fg-muted hover:text-fg'"
                data-result="messages"
                @click="selected = 'messages'"
            >
                Messages
                <span v-if="run && run.statements.some((s) => s.status === 'failed')" class="ml-0.5 text-[11px] text-danger">●</span>
            </button>

            <div class="ml-auto flex shrink-0 items-center gap-1 pl-2 text-[11.5px] text-fg-muted">
                <template v-if="running">
                    <LoaderCircle class="size-3.5 animate-spin" /> Running… {{ formatMs(elapsedMs) }}
                </template>
                <template v-else-if="current">
                    <span>{{ plural(current.rowCount, 'row') }} · {{ formatMs(current.statement.timeMs) }}</span>
                    <template v-if="canExport && !current.rowsOmitted">
                        <button
                            type="button"
                            class="ml-2 flex h-6 items-center gap-1 rounded px-1.5 hover:bg-hover hover:text-fg"
                            title="Export the rows shown as CSV"
                            data-testid="export-csv"
                            @click="exportAs('csv')"
                        >
                            <Download class="size-3.5" /> CSV
                        </button>
                        <button
                            type="button"
                            class="flex h-6 items-center gap-1 rounded px-1.5 hover:bg-hover hover:text-fg"
                            title="Export the rows shown as JSON"
                            @click="exportAs('json')"
                        >
                            <FileJson class="size-3.5" /> JSON
                        </button>
                    </template>
                    <!-- The full export runs the statement again and keeps its first result set. -->
                    <button
                        v-if="canExport && script && current.part === 0"
                        type="button"
                        class="flex h-6 items-center gap-1 rounded px-1.5 hover:bg-hover hover:text-fg"
                        title="Run the statement again on the server and export every row, also as SQL, Excel or XML"
                        data-testid="export-full"
                        @click="exportFull(current.statement)"
                    >
                        <FileDown class="size-3.5" /> Full Result…
                    </button>
                </template>
                <template v-else-if="run">Total {{ formatMs(run.totalTimeMs) }}</template>
            </div>
        </nav>

        <div
            v-if="current?.truncated"
            class="shrink-0 border-b border-line bg-surface-2 px-3 py-1 text-[11.5px] text-warning"
            role="status"
        >
            Showing the first {{ plural(current.rowCount, 'row') }}: the statement returned more than the row limit. Raise the
            limit or add a WHERE/LIMIT clause to see others<template v-if="canExport && script && current.part === 0">, or export the Full Result</template>.
        </div>

        <div class="min-h-0 flex-1">
            <ResultGrid v-if="current && !current.rowsOmitted" :key="`${run?.runId}-${current.key}`" :columns="current.columns" :rows="current.rows" />

            <div v-else-if="current" class="p-4 text-[12.5px] text-fg-muted">
                This result was not sent: the run reached its limit of result sets or rows. Run the statement on its own to see
                it.
            </div>

            <div v-else class="h-full overflow-auto text-[12.5px]" data-testid="query-messages">
                <div v-if="requestError" class="flex items-start gap-2 border-b border-line px-3 py-2 text-danger" role="alert">
                    <CircleX class="mt-0.5 size-4 shrink-0" />
                    <span class="whitespace-pre-wrap">{{ requestError.message }}</span>
                </div>

                <template v-if="run">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line bg-surface-2 px-3 py-1.5 text-[11.5px] text-fg-muted">
                        <span>
                            {{ plural(run.statementCount, 'statement') }} · {{ formatMs(run.totalTimeMs) }}
                            <template v-if="run.database"> · {{ run.database }}</template>
                        </span>
                        <span v-if="run.readOnly" class="flex items-center gap-1"><Lock class="size-3" /> Read-only</span>
                        <span v-if="run.cancelled" class="flex items-center gap-1 text-warning"><Ban class="size-3" /> Cancelled</span>
                        <span v-if="run.notRun > 0" class="text-warning">{{ plural(run.notRun, 'statement') }} not run</span>
                        <span v-if="run.transactionRolledBack" class="flex items-center gap-1 text-warning">
                            <Undo2 class="size-3" />
                            <span data-testid="rolled-back">{{
                                engine === 'oracle'
                                    ? 'Changes not committed in this run were rolled back: add COMMIT to keep them.'
                                    : 'A transaction left open by the script was rolled back'
                            }}</span>
                        </span>
                    </div>

                    <ol>
                        <li
                            v-for="statement in run.statements"
                            :key="statement.index"
                            class="flex cursor-pointer items-start gap-2 border-b border-line px-3 py-1.5 hover:bg-hover"
                            :data-status="statement.status"
                            title="Select this statement in the editor"
                            @click="emit('reveal', statement)"
                        >
                            <CircleCheck v-if="statement.status === 'succeeded'" class="mt-0.5 size-3.5 shrink-0 text-success" />
                            <Ban v-else-if="statement.status === 'cancelled'" class="mt-0.5 size-3.5 shrink-0 text-warning" />
                            <CircleX v-else class="mt-0.5 size-3.5 shrink-0 text-danger" />
                            <div class="min-w-0 flex-1">
                                <code class="block truncate font-mono text-[12px]">{{ firstLine(statement.sql) }}</code>
                                <p
                                    class="whitespace-pre-wrap text-[11.5px]"
                                    :class="statement.status === 'failed' ? 'text-danger' : 'text-fg-muted'"
                                >
                                    {{ outcome(statement) }}
                                    <template v-if="statement.error?.sqlState"> (SQLSTATE {{ statement.error.sqlState }})</template>
                                </p>
                                <p v-for="(message, i) in statement.messages" :key="i" class="text-[11.5px] text-fg-muted">{{ message }}</p>
                            </div>
                            <span class="shrink-0 text-[11px] text-fg-subtle">{{ formatMs(statement.timeMs) }}</span>
                        </li>
                    </ol>
                </template>

                <p v-else-if="!requestError && !running" class="px-3 py-4 text-fg-muted">
                    Run a query to see its results here. Ctrl+Enter runs the script (or the selection); Ctrl+Shift+Enter runs
                    the statement at the cursor.
                </p>
            </div>
        </div>
    </div>
</template>
