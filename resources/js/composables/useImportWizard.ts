import { computed, inject, reactive, ref, shallowRef, watch, type InjectionKey } from 'vue';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useConnectionsStore } from '@/stores/connections';
import { useImportsStore } from '@/stores/imports';
import type { DataImport, DateOrder, DuplicateAction, ImportFormat, ImportInspection, ImportTarget, ReaderOptions, StartImportPayload } from '@/types/imports';
import type { SchemaPlan, TableDefinition } from '@/types/schema';
import { formatFromName, matchColumns, missingColumns } from '@/utils/importMapping';

export type ImportStep = 'file' | 'preview' | 'columns' | 'options' | 'sql';

/** A column of the new table, made from one field of the file. */
export interface NewColumn {
    field: string;
    include: boolean;
    name: string;
    type: string;
    primaryKey: boolean;
}

const DDL_DELAY_MS = 300;

const message = (caught: unknown, fallback: string): string => {
    const error = caught instanceof ApiError ? caught : null;

    return Object.values(error?.fieldErrors ?? {})[0]?.[0] ?? error?.message ?? fallback;
};

/** A table name from a file name: its letters, digits and _ (else "imported"). */
function tableName(fileName: string): string {
    const base = fileName.replace(/\.[^.]*$/, '').replace(/[^\p{L}\p{N}_]+/gu, '_').replace(/^_+|_+$/g, '');

    return base === '' ? 'imported' : base.slice(0, 64);
}

/**
 * The state and steps of the import wizard: the file is uploaded, read by the worker
 * (also for the preview), mapped to columns, and started. Shared by its step components.
 */
export function useImportWizard(target: ImportTarget) {
    const imports = useImportsStore();
    const connections = useConnectionsStore();

    const step = ref<ImportStep>('file');
    const file = shallowRef<File | null>(null);
    const format = ref<ImportFormat>(target.kind === 'sql' ? 'sql' : 'csv');
    const sent = ref(0);
    const uploading = ref(false);
    const item = shallowRef<DataImport | null>(null);
    const started = ref(false);
    const error = ref<string | null>(null);
    let controller = new AbortController();

    /* ----- Reading the file ----- */

    const reader = reactive<ReaderOptions>({ delimiter: ',', header: true, encoding: 'utf-8', nullText: '', undoFormulaProtection: false, sheet: null });
    const inspection = shallowRef<ImportInspection | null>(null);
    const reading = ref(false);
    let readId = 0;

    function chooseFile(chosen: File | null): void {
        file.value = chosen;

        if (chosen && target.kind !== 'sql') {
            format.value = formatFromName(chosen.name);
            newTable.name = tableName(chosen.name);
            reader.delimiter = /\.tsv$/i.test(chosen.name) ? '\t' : ',';
        }
    }

    /** What the worker reads, for the format: options it does not use are left out. */
    function readerOptions(): Partial<ReaderOptions> {
        switch (format.value) {
            case 'csv':
                return { delimiter: reader.delimiter, header: reader.header, encoding: reader.encoding, nullText: reader.nullText, undoFormulaProtection: reader.undoFormulaProtection };
            case 'txt':
                return { header: reader.header, encoding: reader.encoding };
            case 'xlsx':
                return { header: reader.header, sheet: reader.sheet };
            default:
                return {};
        }
    }

    /** Read the file again with the current options. An older answer never replaces a newer one. */
    async function read(): Promise<void> {
        const current = item.value;

        if (!current) {
            return;
        }

        const id = ++readId;
        reading.value = true;
        error.value = null;

        try {
            const found = await imports.inspect(current.id, readerOptions(), controller.signal);

            if (id === readId) {
                inspection.value = found.inspection;
                item.value = found;
                applyInspection();
            }
        } catch (caught) {
            if (id === readId && !(caught instanceof ApiError && caught.code === 'aborted')) {
                error.value = message(caught, 'The file could not be read.');
            }
        } finally {
            if (id === readId) {
                reading.value = false;
            }
        }
    }

    /** Upload the file, then have it read. */
    async function upload(): Promise<void> {
        if (!file.value || uploading.value) {
            return;
        }

        uploading.value = true;
        error.value = null;
        sent.value = 0;

        try {
            item.value = await imports.upload(target, file.value, format.value, (done) => (sent.value = done), controller.signal);
            step.value = format.value === 'sql' ? 'sql' : 'preview';
        } catch (caught) {
            if (!(caught instanceof ApiError && caught.code === 'aborted')) {
                error.value = message(caught, 'The file could not be uploaded.');
            }

            return;
        } finally {
            uploading.value = false;
        }

        await read();
    }

    /* ----- Columns ----- */

    const fields = computed(() => inspection.value?.fields ?? []);
    const table = computed(() => inspection.value?.table ?? null);
    /** Existing table: field → column (null: skipped). */
    const mapping = ref<Record<string, string | null>>({});
    const newTable = reactive({ name: tableName(''), columns: [] as NewColumn[] });

    function applyInspection(): void {
        const names = fields.value.map((field) => field.name);

        if (table.value) {
            const matched = matchColumns(names, table.value.columns);
            const known = new Set(table.value.columns.map((column) => column.name));
            mapping.value = Object.fromEntries(
                names.map((name) => {
                    const before = mapping.value[name];

                    return [name, before !== undefined && (before === null || known.has(before)) ? before : (matched[name] ?? null)];
                }),
            );
        } else if (target.kind === 'new-table') {
            const before = new Map(newTable.columns.map((column) => [column.field, column]));
            newTable.columns = fields.value.map(
                (field) => before.get(field.name) ?? { field: field.name, include: true, name: field.name, type: field.suggestedType ?? 'TEXT', primaryKey: false },
            );
        }
    }

    const missing = computed(() => (table.value ? missingColumns(table.value.columns, mapping.value) : []));

    const mappings = computed<{ field: string; column: string }[]>(() =>
        target.kind === 'new-table'
            ? newTable.columns.filter((column) => column.include).map((column) => ({ field: column.field, column: column.name.trim() }))
            : Object.entries(mapping.value)
                  .filter((entry): entry is [string, string] => entry[1] !== null)
                  .map(([field, column]) => ({ field, column })),
    );

    const definition = computed<TableDefinition>(() => {
        const included = newTable.columns.filter((column) => column.include);

        return {
            name: newTable.name.trim(),
            columns: included.map((column) => ({
                name: column.name.trim(),
                originalName: null,
                type: column.type.trim(),
                nullable: !column.primaryKey,
                default: { kind: 'none', value: null },
                autoIncrement: false,
                comment: null,
                charset: null,
                collation: null,
                onUpdate: null,
                generationExpression: null,
                lockReason: null,
            })),
            primaryKey: included.filter((column) => column.primaryKey).map((column) => column.name.trim()),
            primaryKeyName: null,
            indexes: [],
            foreignKeys: [],
            options: { comment: null, engine: null, charset: null, collation: null },
            checkConstraints: [],
            originalSql: null,
        };
    });

    /** The DDL of the new table, for exactly the definition shown (null while it is asked for). */
    const ddl = shallowRef<SchemaPlan | null>(null);
    const ddlError = ref<string | null>(null);
    let ddlId = 0;
    let ddlTimer: ReturnType<typeof setTimeout> | undefined;

    async function askDdl(id: number): Promise<void> {
        try {
            const plan = await schemaApi.preview(target.connectionId, { database: target.database, schema: target.schema, table: null, definition: definition.value, baseVersion: null });

            if (id === ddlId) {
                ddl.value = plan;
            }
        } catch (caught) {
            if (id === ddlId) {
                ddlError.value = message(caught, 'The SQL of the new table could not be made.');
            }
        }
    }

    watch(
        () => (target.kind === 'new-table' && step.value !== 'file' && step.value !== 'preview' ? JSON.stringify(definition.value) : null),
        (shown) => {
            clearTimeout(ddlTimer);
            const id = ++ddlId;
            ddl.value = null;
            ddlError.value = null;

            if (shown !== null && newTable.columns.some((column) => column.include)) {
                ddlTimer = setTimeout(() => void askDdl(id), DDL_DELAY_MS);
            }
        },
    );

    /* ----- Options ----- */

    const choices = reactive({
        duplicates: 'report' as DuplicateAction,
        key: 0,
        badRows: 'stop' as 'stop' | 'skip',
        maxBadRows: 1000,
        dateOrder: 'iso' as DateOrder,
        acceptNoRollback: false,
    });

    /** Keys of the table whose every column has a field. */
    const usableKeys = computed(() => {
        const mapped = new Set(mappings.value.map((entry) => entry.column));

        return (table.value?.keys ?? []).filter((key) => key.length > 0 && key.every((column) => mapped.has(column)));
    });

    const engine = computed(() => connections.byId(target.connectionId)?.type ?? '');
    const decidesByAnyKey = computed(() => engine.value === 'mysql' || engine.value === 'mariadb');
    const noRollback = computed(() => table.value?.transactional === false);

    /* ----- Moving on ----- */

    const workerMissing = computed(() => imports.loaded && imports.worker.status === 'offline');

    /** Why Next or Start cannot be used on this step; null when it can. */
    const problem = computed<string | null>(() => {
        switch (step.value) {
            case 'file':
                return file.value ? null : 'Choose a file.';
            case 'preview':
                if (reading.value) {
                    return 'Reading the file…';
                }

                return inspection.value?.error ? 'Correct the options so that the file can be read.' : !inspection.value || fields.value.length === 0 ? 'No fields were found in the file.' : null;
            case 'columns':
                if (target.kind === 'new-table') {
                    if (newTable.name.trim() === '') {
                        return 'Enter a name for the new table.';
                    }

                    if (mappings.value.length === 0 || mappings.value.some((entry) => entry.column === '')) {
                        return 'Every column of the new table needs a name.';
                    }

                    return ddlError.value ?? (ddl.value ? null : 'Making the SQL of the new table…');
                }

                if (mappings.value.length === 0) {
                    return 'Choose a column for at least one field.';
                }

                return missing.value.length > 0 ? `These columns need a value and have no default: ${missing.value.join(', ')}.` : null;
            case 'options':
                if (choices.badRows === 'skip' && !(Number.isInteger(choices.maxBadRows) && choices.maxBadRows >= 1 && choices.maxBadRows <= 100_000)) {
                    return 'The most bad rows to skip is a number from 1 to 100,000.';
                }

                return noRollback.value && !choices.acceptNoRollback ? 'Confirm that rows written stay after a failure.' : null;
            case 'sql':
                return inspection.value?.error ? inspection.value.error.message : !inspection.value ? 'Reading the file…' : null;
        }
    });

    const STEPS: ImportStep[] = ['file', 'preview', 'columns', 'options'];
    const isLast = computed(() => step.value === 'options' || step.value === 'sql');

    /** Go to the next step, or start the import on the last one: true once it is started. */
    async function next(): Promise<boolean> {
        if (problem.value) {
            return false;
        }

        if (step.value === 'file') {
            await upload();
        } else if (isLast.value) {
            return start();
        } else {
            step.value = STEPS[STEPS.indexOf(step.value) + 1] ?? step.value;
        }

        return false;
    }

    function back(): void {
        if (step.value === 'preview' || step.value === 'sql') {
            return;
        }

        step.value = STEPS[STEPS.indexOf(step.value) - 1] ?? step.value;
    }

    const starting = ref(false);

    function payload(): StartImportPayload | Record<string, never> {
        if (format.value === 'sql') {
            return {};
        }

        const key = choices.duplicates === 'report' ? null : (usableKeys.value[choices.key] ?? null);

        return {
            mappings: mappings.value,
            newTable: target.kind === 'new-table' && ddl.value ? { definition: definition.value, planHash: ddl.value.planHash } : null,
            duplicates: key === null ? 'report' : choices.duplicates,
            key,
            badRows: choices.badRows,
            maxBadRows: choices.maxBadRows,
            dateOrder: choices.dateOrder,
            acceptNoRollback: noRollback.value && choices.acceptNoRollback,
        };
    }

    async function start(): Promise<boolean> {
        const current = item.value;

        if (!current || starting.value) {
            return false;
        }

        starting.value = true;
        error.value = null;

        try {
            await imports.start(current.id, payload());
            started.value = true;

            return true;
        } catch (caught) {
            error.value = message(caught, 'The import could not be started.');

            return false;
        } finally {
            starting.value = false;
        }
    }

    /** Closing: stop the upload or the wait, and delete the file of an import not started. */
    function close(): void {
        controller.abort();
        controller = new AbortController();
        clearTimeout(ddlTimer);

        if (item.value && !started.value) {
            void imports.discard(item.value.id);
        }
    }

    return {
        target,
        step,
        file,
        format,
        sent,
        uploading,
        item,
        started,
        error,
        reader,
        inspection,
        reading,
        fields,
        table,
        mapping,
        newTable,
        missing,
        ddl,
        ddlError,
        choices,
        usableKeys,
        decidesByAnyKey,
        noRollback,
        workerMissing,
        problem,
        isLast,
        starting,
        chooseFile,
        read,
        next,
        back,
        close,
    };
}

export type ImportWizardState = ReturnType<typeof useImportWizard>;

export const importWizardKey: InjectionKey<ImportWizardState> = Symbol('importWizard');

export function useImportWizardState(): ImportWizardState {
    const state = inject(importWizardKey);

    if (!state) {
        throw new Error('An import wizard step is used outside the wizard.');
    }

    return state;
}
