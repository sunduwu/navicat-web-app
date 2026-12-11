<script setup lang="ts">
import { Plus, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';
import { FILTER_OPERATORS, type DataColumn, type FilterOperator, type RowFilter } from '@/types/data';

const props = defineProps<{
    columns: DataColumn[];
    /** The filter in effect (applied to the rows shown). */
    filter: RowFilter;
    disabled: boolean;
}>();

const emit = defineEmits<{ apply: [filter: RowFilter]; close: [] }>();

const OPERATOR_LABELS: Record<FilterOperator, string> = {
    eq: '=',
    ne: '≠',
    lt: '<',
    lte: '≤',
    gt: '>',
    gte: '≥',
    contains: 'contains',
    not_contains: 'does not contain',
    starts_with: 'begins with',
    ends_with: 'ends with',
    is_null: 'is NULL',
    is_not_null: 'is not NULL',
    is_empty: 'is empty',
    is_not_empty: 'is not empty',
};

const VALUELESS: FilterOperator[] = ['is_null', 'is_not_null', 'is_empty', 'is_not_empty'];

interface DraftCondition {
    column: string;
    operator: FilterOperator;
    value: string;
}

const matchAll = ref(true);
const conditions = ref<DraftCondition[]>([]);

function load(filter: RowFilter): void {
    matchAll.value = filter.matchAll;
    conditions.value = filter.conditions.map((condition) => ({ ...condition, value: condition.value ?? '' }));

    if (conditions.value.length === 0) {
        add();
    }
}

watch(() => props.filter, load, { immediate: true });

function add(): void {
    conditions.value.push({ column: props.columns[0]?.name ?? '', operator: 'eq', value: '' });
}

function remove(index: number): void {
    conditions.value.splice(index, 1);
}

function needsValue(operator: FilterOperator): boolean {
    return !VALUELESS.includes(operator);
}

function apply(): void {
    emit('apply', {
        matchAll: matchAll.value,
        conditions: conditions.value
            .filter((condition) => condition.column !== '')
            .map((condition) =>
                needsValue(condition.operator)
                    ? { column: condition.column, operator: condition.operator, value: condition.value }
                    : { column: condition.column, operator: condition.operator },
            ),
    });
}

function clear(): void {
    conditions.value = [];
    add();
    emit('apply', { matchAll: matchAll.value, conditions: [] });
}
</script>

<template>
    <form class="space-y-1.5 border-b border-line bg-surface-2 px-3 py-2 text-[12px]" aria-label="Filter rows" @submit.prevent="apply">
        <div class="flex items-center gap-2">
            <span class="text-fg-muted">Rows where</span>
            <select v-model="matchAll" class="h-6 rounded border border-line bg-surface px-1" aria-label="Combine conditions with" :disabled="disabled">
                <option :value="true">all</option>
                <option :value="false">any</option>
            </select>
            <span class="text-fg-muted">of these are true</span>
            <button type="button" class="ml-auto rounded p-1 text-fg-muted hover:bg-hover hover:text-fg" title="Close the filter" @click="emit('close')">
                <X class="size-3.5" />
            </button>
        </div>

        <div v-for="(condition, index) in conditions" :key="index" class="flex items-center gap-1.5" data-testid="filter-condition">
            <select v-model="condition.column" class="h-6 max-w-48 rounded border border-line bg-surface px-1" aria-label="Column" :disabled="disabled">
                <option v-for="column in columns" :key="column.name" :value="column.name">{{ column.name }}</option>
            </select>
            <select v-model="condition.operator" class="h-6 rounded border border-line bg-surface px-1" aria-label="Operator" :disabled="disabled">
                <option v-for="operator in FILTER_OPERATORS" :key="operator" :value="operator">{{ OPERATOR_LABELS[operator] }}</option>
            </select>
            <input
                v-if="needsValue(condition.operator)"
                v-model="condition.value"
                type="text"
                maxlength="1000"
                class="h-6 w-56 rounded border border-line bg-surface px-1.5 font-mono"
                aria-label="Value"
                placeholder="value"
                :disabled="disabled"
            />
            <button type="button" class="rounded p-1 text-fg-muted hover:bg-hover hover:text-fg" title="Remove this condition" :disabled="disabled" @click="remove(index)">
                <X class="size-3.5" />
            </button>
        </div>

        <div class="flex items-center gap-2 pt-0.5">
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover disabled:opacity-50"
                :disabled="disabled || conditions.length >= 20"
                @click="add"
            >
                <Plus class="size-3" /> Condition
            </button>
            <span class="text-[11px] text-fg-subtle">Values are compared by the database; text comparisons follow its collation.</span>
            <button type="button" class="ml-auto h-6 rounded border border-line px-2.5 hover:bg-hover disabled:opacity-50" :disabled="disabled" @click="clear">
                Clear
            </button>
            <button type="submit" class="h-6 rounded bg-accent px-2.5 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50" :disabled="disabled">
                Apply Filter
            </button>
        </div>
    </form>
</template>
