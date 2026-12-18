import type { ColumnMeta, ObjectMeta } from '@/types/explorer';
import {
    completionContext,
    keywordsFor,
    quoteIdentifier,
    statementBounds,
    tableReferences,
    type TableReference,
} from '@/editor/sqlAnalysis';

export type Monaco = typeof import('@/editor/monaco');
type Model = import('@/editor/monaco').editor.ITextModel;
type Position = import('@/editor/monaco').Position;
type CompletionItem = import('@/editor/monaco').languages.CompletionItem;

/**
 * Where a query tab's suggestions come from: the explorer API (tables, views) and the
 * structure API (columns) for the tab's connection and database. Results are cached by
 * the owner (the tab), so typing does not query the server again.
 */
export interface CompletionSource {
    engine: string;
    tables: () => Promise<ObjectMeta[]>;
    columns: (schema: string | null, table: string) => Promise<ColumnMeta[]>;
}

const sources = new Map<string, CompletionSource>();
let loading: Promise<Monaco> | null = null;

export const LIGHT_THEME = 'dbstudio-light';
export const DARK_THEME = 'dbstudio-dark';

/** Load Monaco once (a separate chunk) and register DB Studio's themes and providers. */
export function loadMonaco(): Promise<Monaco> {
    loading ??= import('@/editor/monaco').then((monaco) => {
        defineThemes(monaco);

        for (const language of ['mysql', 'pgsql', 'sql']) {
            monaco.languages.registerCompletionItemProvider(language, {
                triggerCharacters: ['.'],
                provideCompletionItems: (model, position) => provideCompletions(monaco, model, position),
            });
        }

        return monaco;
    });

    return loading;
}

/** Give a model its completion source. Returns the function that detaches it. */
export function attachCompletionSource(model: Model, source: CompletionSource): () => void {
    const key = model.uri.toString();
    sources.set(key, source);

    return () => {
        if (sources.get(key) === source) {
            sources.delete(key);
        }
    };
}

function defineThemes(monaco: Monaco): void {
    // Colours follow the app's design tokens (resources/css/app.css).
    monaco.editor.defineTheme(LIGHT_THEME, {
        base: 'vs',
        inherit: true,
        rules: [],
        colors: {
            'editor.background': '#ffffff',
            'editorLineNumber.foreground': '#8a93a3',
            'editor.lineHighlightBackground': '#f5f7fa',
            'editorGutter.background': '#ffffff',
        },
    });
    monaco.editor.defineTheme(DARK_THEME, {
        base: 'vs-dark',
        inherit: true,
        rules: [],
        colors: {
            'editor.background': '#1c1f26',
            'editorLineNumber.foreground': '#6b7383',
            'editor.lineHighlightBackground': '#21252d',
            'editorGutter.background': '#1c1f26',
        },
    });
}

function sameName(a: string, b: string): boolean {
    return a.localeCompare(b, undefined, { sensitivity: 'accent' }) === 0;
}

/** The object a reference points at, among the database's tables and views. */
function resolve(reference: Pick<TableReference, 'schema' | 'name'>, objects: ObjectMeta[]): ObjectMeta | undefined {
    return (
        objects.find((object) => sameName(object.name, reference.name) && (reference.schema === null || sameName(object.schema ?? '', reference.schema))) ??
        undefined
    );
}

async function provideCompletions(
    monaco: Monaco,
    model: Model,
    position: Position,
): Promise<{ suggestions: CompletionItem[] }> {
    const source = sources.get(model.uri.toString());
    const word = model.getWordUntilPosition(position);
    const range = new monaco.Range(position.lineNumber, word.startColumn, position.lineNumber, word.endColumn);
    const engine = source?.engine ?? '';
    const Kind = monaco.languages.CompletionItemKind;

    const text = model.getValue();
    const offset = model.getOffsetAt(position);
    const bounds = statementBounds(text, offset, engine);
    const statement = text.slice(bounds.start, bounds.end);
    const context = completionContext(text.slice(bounds.start, offset));

    const keywordItems = (): CompletionItem[] =>
        keywordsFor(engine).map((keyword) => ({
            label: keyword,
            kind: Kind.Keyword,
            insertText: keyword,
            range,
            sortText: `3${keyword}`,
        }));

    if (!source) {
        return { suggestions: context.kind === 'any' ? keywordItems() : [] };
    }

    let objects: ObjectMeta[] = [];

    try {
        objects = await source.tables();
    } catch {
        // Metadata unavailable (disconnected…): keywords still work.
    }

    const tableItem = (object: ObjectMeta, withSchema: boolean): CompletionItem => ({
        label: { label: object.name, description: object.schema && withSchema ? object.schema : undefined },
        kind: object.kind === 'table' ? Kind.Struct : Kind.Interface,
        detail: object.kind === 'table' ? 'table' : object.kind.replace('_', ' '),
        documentation: object.comment ?? undefined,
        insertText: quoteIdentifier(object.name, engine),
        range,
        sortText: `1${object.name}`,
    });

    const columnItems = async (object: ObjectMeta, label: string | null): Promise<CompletionItem[]> => {
        try {
            const columns = await source.columns(object.schema, object.name);

            return columns.map((column) => ({
                label: { label: column.name, description: label ?? undefined },
                kind: Kind.Field,
                detail: `${column.dataType}${column.nullable ? '' : ' NOT NULL'}${column.primaryKey ? ' · PK' : ''}`,
                documentation: column.comment ?? undefined,
                insertText: quoteIdentifier(column.name, engine),
                range,
                sortText: `0${String(column.position).padStart(4, '0')}`,
            }));
        } catch {
            return [];
        }
    };

    if (context.kind === 'table') {
        return { suggestions: objects.map((object) => tableItem(object, true)) };
    }

    const references = tableReferences(statement);

    if (context.kind === 'member') {
        const byAlias = references.find((reference) => reference.alias !== null && sameName(reference.alias, context.qualifier));
        const target = resolve(byAlias ?? { schema: null, name: context.qualifier }, objects);

        if (target) {
            return { suggestions: await columnItems(target, null) };
        }

        // "schema." → that schema's tables.
        const inSchema = objects.filter((object) => object.schema !== null && sameName(object.schema, context.qualifier));

        return { suggestions: inSchema.map((object) => tableItem(object, false)) };
    }

    // Anywhere else: the columns of the statement's tables, then tables, then keywords.
    const referenced = references
        .map((reference) => ({ reference, object: resolve(reference, objects) }))
        .filter((entry): entry is { reference: TableReference; object: ObjectMeta } => entry.object !== undefined)
        .slice(0, 8);
    const columnLists = await Promise.all(
        referenced.map(({ reference, object }) => columnItems(object, reference.alias ?? object.name)),
    );

    return {
        suggestions: [
            ...columnLists.flat(),
            ...objects.map((object) => ({ ...tableItem(object, true), sortText: `2${object.name}` })),
            ...keywordItems(),
        ],
    };
}
