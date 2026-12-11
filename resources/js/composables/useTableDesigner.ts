import { computed, reactive, ref, toRaw, type ComputedRef } from 'vue';
import type { ColumnDefinition, ForeignKeyDefinition, IndexDefinition, SchemaEditorInfo, TableDefinition } from '@/types/schema';

export type DesignerObject = 'column' | 'index' | 'foreignKey';

export interface TableDesigner {
    /** The definition being edited (reactive). */
    model: TableDefinition;
    /** Whether the model differs from the definition last passed to reset(). */
    dirty: ComputedRef<boolean>;
    /** What must be fixed before the definition can be previewed. */
    problems: ComputedRef<string[]>;
    addColumn(): void;
    removeColumn(index: number): void;
    moveColumn(index: number, delta: number): void;
    /** Changes a column's attributes (not its name: use rename). Locked columns are left alone. */
    updateColumn(index: number, patch: Partial<Omit<ColumnDefinition, 'name' | 'originalName' | 'lockReason' | 'generationExpression'>>): void;
    togglePrimaryKey(name: string): void;
    addIndex(): void;
    removeIndex(index: number): void;
    updateIndex(index: number, patch: Partial<Pick<IndexDefinition, 'columns' | 'kind' | 'method'>>): void;
    addForeignKey(): void;
    removeForeignKey(index: number): void;
    updateForeignKey(index: number, patch: Partial<Omit<ForeignKeyDefinition, 'name' | 'originalName'>>): void;
    /** Renames a column (and every reference to it), an index or a foreign key. */
    rename(kind: DesignerObject, index: number, newName: string): void;
    reset(definition: TableDefinition | null): void;
    /** A plain copy of the model, to send to the server. */
    toDesired(): TableDefinition;
}

function emptyTable(): TableDefinition {
    return {
        name: '',
        columns: [],
        primaryKey: [],
        primaryKeyName: null,
        indexes: [],
        foreignKeys: [],
        options: { comment: null, engine: null, charset: null, collation: null },
        checkConstraints: [],
        originalSql: null,
    };
}

function copy(definition: TableDefinition): TableDefinition {
    return JSON.parse(JSON.stringify(definition)) as TableDefinition;
}

function uniqueName(prefix: string, taken: string[]): string {
    const lower = new Set(taken.map((name) => name.toLowerCase()));

    for (let n = 1; ; n++) {
        const name = `${prefix}${n}`;

        if (!lower.has(name.toLowerCase())) {
            return name;
        }
    }
}

function duplicates(names: string[]): string[] {
    const seen = new Map<string, number>();
    const found: string[] = [];

    for (const name of names) {
        const key = name.toLowerCase();
        const count = (seen.get(key) ?? 0) + 1;
        seen.set(key, count);

        if (count === 2 && name.trim() !== '') {
            found.push(name);
        }
    }

    return found;
}

/**
 * The table designer's editable state: the definition, edits that keep every reference
 * consistent (a renamed or removed column is renamed or removed in the primary key,
 * indexes and foreign keys), and the problems to fix before a preview. The server
 * checks everything again; this only keeps the user from sending what cannot work.
 */
export function useTableDesigner(initial: TableDefinition | null, info: SchemaEditorInfo): TableDesigner {
    const model = reactive<TableDefinition>(copy(initial ?? emptyTable()));
    const baseline = ref(JSON.stringify(model));

    const dirty = computed(() => JSON.stringify(model) !== baseline.value);

    const problems = computed(() => {
        const found: string[] = [];

        if (model.name.trim() === '') {
            found.push('The table needs a name.');
        }

        if (model.columns.length === 0) {
            found.push('A table needs at least one column.');
        }

        for (const name of duplicates(model.columns.map((c) => c.name))) {
            found.push(`Column “${name}” appears more than once.`);
        }

        for (const column of model.columns) {
            if (column.name.trim() === '') {
                found.push('Every column needs a name.');
            } else if (column.type.trim() === '' && column.lockReason === null) {
                found.push(`Column “${column.name}” needs a type.`);
            }
        }

        for (const name of duplicates(model.indexes.map((i) => i.name))) {
            found.push(`Index “${name}” appears more than once.`);
        }

        for (const index of model.indexes) {
            if (index.name.trim() === '') {
                found.push('Every index needs a name.');
            } else if (index.columns.length === 0) {
                found.push(`Index “${index.name}” needs at least one column.`);
            }
        }

        for (const name of duplicates(model.foreignKeys.map((k) => k.name))) {
            found.push(`Foreign key “${name}” appears more than once.`);
        }

        for (const key of model.foreignKeys) {
            const label = key.name.trim() === '' ? 'A foreign key' : `Foreign key “${key.name}”`;

            if (key.name.trim() === '') {
                found.push('Every foreign key needs a name.');
            } else if (key.referencedTable.trim() === '') {
                found.push(`${label} needs a referenced table.`);
            } else if (key.columns.length === 0 || key.columns.length !== key.referencedColumns.length) {
                found.push(`${label} needs as many referenced columns as columns.`);
            }
        }

        return found;
    });

    const locked = (index: number): boolean => (model.columns[index]?.lockReason ?? null) !== null;

    /*
     * Keys refer to columns by name, and a name is typed one keystroke at a time. While a
     * column's name equals another column's, the keys cannot tell them apart: the column
     * keeps the name its keys use here until its name is unique again.
     */
    const keyNames = new WeakMap<ColumnDefinition, string>();
    const keyName = (column: ColumnDefinition): string => keyNames.get(toRaw(column)) ?? column.name;
    const heldByAnother = (name: string, column: ColumnDefinition): boolean => model.columns.some((other) => toRaw(other) !== toRaw(column) && other.name === name);

    function replaceColumnName(from: string, to: string | null): void {
        const swap = (names: string[]): string[] => (to === null ? names.filter((n) => n !== from) : names.map((n) => (n === from ? to : n)));

        model.primaryKey = swap(model.primaryKey);

        for (const index of model.indexes) {
            index.columns = swap(index.columns);
        }

        for (const key of model.foreignKeys) {
            if (to === null) {
                // Keep the column pairs aligned: drop the referenced column at the same place.
                const keep = key.columns.map((name) => name !== from);
                key.referencedColumns = key.referencedColumns.filter((_, i) => keep[i] ?? true);
            }

            key.columns = swap(key.columns);
        }

        if (to === null) {
            model.indexes = model.indexes.filter((index) => index.columns.length > 0 || index.originalName === null);
            model.foreignKeys = model.foreignKeys.filter((key) => key.columns.length > 0 || key.originalName === null);
        }
    }

    return {
        model,
        dirty,
        problems,

        addColumn() {
            model.columns.push({
                name: uniqueName('column', model.columns.map((c) => c.name)),
                originalName: null,
                type: info.types[0] ?? 'int',
                nullable: true,
                default: { kind: 'none', value: null },
                autoIncrement: false,
                comment: null,
                charset: null,
                collation: null,
                onUpdate: null,
                generationExpression: null,
                lockReason: null,
            });
        },

        removeColumn(index) {
            const column = model.columns[index];

            if (column === undefined) {
                return;
            }

            const name = keyName(column);
            model.columns.splice(index, 1);

            if (!heldByAnother(name, column)) {
                replaceColumnName(name, null);
            }
        },

        moveColumn(index, delta) {
            const target = index + delta;

            if (index < 0 || index >= model.columns.length || target < 0 || target >= model.columns.length) {
                return;
            }

            const [column] = model.columns.splice(index, 1);

            if (column !== undefined) {
                model.columns.splice(target, 0, column);
            }
        },

        updateColumn(index, patch) {
            const column = model.columns[index];

            if (column === undefined || locked(index)) {
                return;
            }

            // Key and auto-increment columns never allow NULL (PostgreSQL refuses it).
            const keyColumn = column.autoIncrement || model.primaryKey.includes(column.name);
            const { nullable, ...rest } = patch;
            Object.assign(column, rest);

            if (nullable !== undefined && !(nullable && keyColumn)) {
                column.nullable = nullable;
            }

            if (patch.autoIncrement === true) {
                column.default = { kind: 'none', value: null };
                column.nullable = false;
            }
        },

        togglePrimaryKey(name) {
            if (model.primaryKey.includes(name)) {
                model.primaryKey = model.primaryKey.filter((n) => n !== name);

                return;
            }

            model.primaryKey = [...model.primaryKey, name];
            const column = model.columns.find((c) => c.name === name);

            if (column && !column.lockReason) {
                column.nullable = false;
            }
        },

        addIndex() {
            model.indexes.push({
                name: uniqueName(`${model.name || 'table'}_idx_`, model.indexes.map((i) => i.name)),
                originalName: null,
                columns: [],
                kind: 'index',
                method: null,
                constraint: false,
                lockReason: null,
                definition: null,
            });
        },

        removeIndex(index) {
            model.indexes.splice(index, 1);
        },

        updateIndex(index, patch) {
            const target = model.indexes[index];

            if (target !== undefined && target.lockReason === null) {
                Object.assign(target, patch);
            }
        },

        addForeignKey() {
            model.foreignKeys.push({
                name: uniqueName(`${model.name || 'table'}_fk_`, model.foreignKeys.map((k) => k.name)),
                originalName: null,
                columns: [],
                referencedSchema: null,
                referencedTable: '',
                referencedColumns: [],
                onUpdate: null,
                onDelete: null,
            });
        },

        removeForeignKey(index) {
            model.foreignKeys.splice(index, 1);
        },

        updateForeignKey(index, patch) {
            const target = model.foreignKeys[index];

            if (target !== undefined) {
                Object.assign(target, patch);
            }
        },

        rename(kind, index, newName) {
            if (kind === 'column') {
                const column = model.columns[index];

                if (column === undefined || locked(index) || column.name === newName) {
                    return;
                }

                const from = keyName(column);
                column.name = newName;

                if (heldByAnother(from, column) || heldByAnother(newName, column)) {
                    keyNames.set(toRaw(column), from);

                    return;
                }

                keyNames.delete(toRaw(column));
                replaceColumnName(from, newName);
            } else if (kind === 'index') {
                const target = model.indexes[index];

                if (target !== undefined && target.lockReason === null) {
                    target.name = newName;
                }
            } else {
                const target = model.foreignKeys[index];

                if (target !== undefined) {
                    target.name = newName;
                }
            }
        },

        reset(definition) {
            const next = copy(definition ?? emptyTable());
            Object.assign(model, next);
            baseline.value = JSON.stringify(model);
        },

        toDesired() {
            return copy(model);
        },
    };
}
