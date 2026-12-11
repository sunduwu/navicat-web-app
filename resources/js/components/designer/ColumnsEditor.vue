<script setup lang="ts">
import { ArrowDown, ArrowUp, KeyRound, Lock, Plus } from 'lucide-vue-next';
import { computed, ref, useId } from 'vue';
import type { TableDesigner } from '@/composables/useTableDesigner';
import type { ColumnDefinition, DefaultKind, SchemaEditorInfo, TableDefinition } from '@/types/schema';

const props = defineProps<{ designer: TableDesigner; info: SchemaEditorInfo; original: TableDefinition | null }>();

const typesId = useId();
const expressionsId = useId();
const selected = ref<number | null>(null);
const model = computed(() => props.designer.model);
const showComments = computed(() => props.info.tableOptions.includes('comment'));

function changed(column: ColumnDefinition): boolean {
    if (column.originalName === null) {
        return true;
    }

    const before = props.original?.columns.find((c) => c.originalName === column.originalName);

    return before === undefined || JSON.stringify(before) !== JSON.stringify(column);
}

function setDefaultKind(index: number, kind: DefaultKind): void {
    const column = model.value.columns[index];

    if (column) {
        props.designer.updateColumn(index, { default: { kind, value: kind === 'literal' || kind === 'expression' ? (column.default.value ?? '') : null } });
    }
}

function setDefaultValue(index: number, value: string): void {
    const column = model.value.columns[index];

    if (column) {
        props.designer.updateColumn(index, { default: { kind: column.default.kind, value } });
    }
}

function move(delta: number): void {
    if (selected.value === null) {
        return;
    }

    const target = selected.value + delta;
    props.designer.moveColumn(selected.value, delta);

    if (target >= 0 && target < model.value.columns.length) {
        selected.value = target;
    }
}

function remove(index: number): void {
    props.designer.removeColumn(index);
    selected.value = null;
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <div class="min-h-0 flex-1 overflow-auto">
            <table class="w-full border-collapse text-left text-[12.5px]" data-testid="designer-columns">
                <thead class="sticky top-0 z-10 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="w-8 border-b border-line px-2 py-1.5 font-semibold">#</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Name</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Type</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold" title="Allows NULL">Null</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Default</th>
                        <th v-if="info.supportsAutoIncrement" class="border-b border-line px-2 py-1.5 font-semibold" title="Auto increment">AI</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold" title="Primary key">PK</th>
                        <th v-if="showComments" class="border-b border-line px-2 py-1.5 font-semibold">Comment</th>
                        <th class="w-8 border-b border-line px-2 py-1.5"><span class="sr-only">Remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(column, index) in model.columns"
                        :key="index"
                        class="hover:bg-surface-2"
                        :class="[selected === index ? 'bg-selected' : '', changed(column) ? 'shadow-[inset_2px_0_0_var(--color-accent)]' : '']"
                        :data-changed="changed(column) || undefined"
                        @click="selected = index"
                    >
                        <td class="border-b border-line px-2 py-1 text-fg-subtle">
                            <Lock v-if="column.lockReason" class="size-3 text-fg-muted" :aria-label="column.lockReason" :title="column.lockReason" />
                            <template v-else>{{ index + 1 }}</template>
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <input
                                class="h-6 w-full min-w-28 rounded border border-line bg-surface px-1.5 disabled:opacity-60"
                                data-testid="column-name"
                                :value="column.name"
                                :disabled="column.lockReason !== null"
                                :aria-label="`Name of column ${index + 1}`"
                                @input="designer.rename('column', index, ($event.target as HTMLInputElement).value)"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <input
                                class="h-6 w-full min-w-28 rounded border border-line bg-surface px-1.5 font-mono text-[12px] disabled:opacity-60"
                                :value="column.type"
                                :list="typesId"
                                :disabled="column.lockReason !== null"
                                :aria-label="`Type of ${column.name}`"
                                @input="designer.updateColumn(index, { type: ($event.target as HTMLInputElement).value })"
                            />
                            <p v-if="column.generationExpression" class="mt-0.5 truncate font-mono text-[11px] text-fg-muted" :title="column.generationExpression">
                                = {{ column.generationExpression }}
                            </p>
                        </td>
                        <td class="border-b border-line px-2 py-1 text-center">
                            <input
                                type="checkbox"
                                :checked="column.nullable"
                                :disabled="column.lockReason !== null"
                                :aria-label="`${column.name} allows NULL`"
                                @change="designer.updateColumn(index, { nullable: ($event.target as HTMLInputElement).checked })"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <div class="flex items-center gap-1">
                                <select
                                    class="h-6 rounded border border-line bg-surface px-1 text-[12px] disabled:opacity-60"
                                    :value="column.default.kind"
                                    :disabled="column.lockReason !== null || column.autoIncrement"
                                    :aria-label="`Default of ${column.name}`"
                                    @change="setDefaultKind(index, ($event.target as HTMLSelectElement).value as DefaultKind)"
                                >
                                    <option value="none">none</option>
                                    <option value="null">NULL</option>
                                    <option value="literal">value</option>
                                    <option value="expression">expression</option>
                                    <option v-if="column.default.kind === 'preserved'" value="preserved">keep as is</option>
                                </select>
                                <input
                                    v-if="column.default.kind === 'literal' || column.default.kind === 'expression'"
                                    class="h-6 w-full min-w-24 rounded border border-line bg-surface px-1.5 font-mono text-[12px]"
                                    :value="column.default.value ?? ''"
                                    :list="column.default.kind === 'expression' ? expressionsId : undefined"
                                    :aria-label="`Default value of ${column.name}`"
                                    @input="setDefaultValue(index, ($event.target as HTMLInputElement).value)"
                                />
                                <span
                                    v-else-if="column.default.kind === 'preserved'"
                                    class="truncate font-mono text-[11.5px] text-fg-muted"
                                    :title="`${column.default.value ?? ''} (kept unchanged)`"
                                    >{{ column.default.value }}</span
                                >
                            </div>
                        </td>
                        <td v-if="info.supportsAutoIncrement" class="border-b border-line px-2 py-1 text-center">
                            <input
                                type="checkbox"
                                :checked="column.autoIncrement"
                                :disabled="column.lockReason !== null"
                                :aria-label="`${column.name} auto increments`"
                                @change="designer.updateColumn(index, { autoIncrement: ($event.target as HTMLInputElement).checked })"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1 text-center">
                            <label class="inline-flex cursor-pointer items-center">
                                <input
                                    type="checkbox"
                                    class="peer sr-only"
                                    :checked="model.primaryKey.includes(column.name)"
                                    :aria-label="`${column.name} is in the primary key`"
                                    @change="designer.togglePrimaryKey(column.name)"
                                />
                                <KeyRound
                                    class="size-3.5"
                                    :class="model.primaryKey.includes(column.name) ? 'text-warning' : 'text-fg-subtle opacity-40 hover:opacity-100'"
                                />
                            </label>
                        </td>
                        <td v-if="showComments" class="border-b border-line px-2 py-1">
                            <input
                                class="h-6 w-full min-w-24 rounded border border-line bg-surface px-1.5 disabled:opacity-60"
                                :value="column.comment ?? ''"
                                :disabled="column.lockReason !== null"
                                :aria-label="`Comment of ${column.name}`"
                                @input="designer.updateColumn(index, { comment: ($event.target as HTMLInputElement).value || null })"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1 text-center">
                            <button
                                type="button"
                                class="rounded px-1 text-fg-subtle hover:bg-hover hover:text-danger"
                                data-testid="remove-column"
                                :aria-label="`Remove column ${column.name}`"
                                :title="`Remove column ${column.name}`"
                                @click.stop="remove(index)"
                            >
                                −
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <datalist :id="typesId">
                <option v-for="type in info.types" :key="type" :value="type" />
            </datalist>
            <datalist :id="expressionsId">
                <option v-for="expression in info.defaultExpressions" :key="expression" :value="expression" />
            </datalist>
        </div>
        <div class="flex shrink-0 items-center gap-1 border-t border-line px-3 py-1.5 text-[12px]">
            <button type="button" class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover" data-testid="add-column" @click="designer.addColumn()">
                <Plus class="size-3.5" /> Add Column
            </button>
            <template v-if="info.supportsColumnOrder">
                <button
                    type="button"
                    class="flex h-6 items-center rounded px-1.5 hover:bg-hover disabled:opacity-40"
                    :disabled="selected === null || selected === 0"
                    aria-label="Move the selected column up"
                    title="Move up"
                    @click="move(-1)"
                >
                    <ArrowUp class="size-3.5" />
                </button>
                <button
                    type="button"
                    class="flex h-6 items-center rounded px-1.5 hover:bg-hover disabled:opacity-40"
                    :disabled="selected === null || selected === model.columns.length - 1"
                    aria-label="Move the selected column down"
                    title="Move down"
                    @click="move(1)"
                >
                    <ArrowDown class="size-3.5" />
                </button>
            </template>
            <span v-else class="ml-1 text-fg-muted">New columns are added at the end in this engine.</span>
        </div>
    </div>
</template>
