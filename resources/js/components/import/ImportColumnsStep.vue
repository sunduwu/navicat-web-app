<script setup lang="ts">
import { LoaderCircle } from 'lucide-vue-next';
import { computed } from 'vue';
import { useImportWizardState } from '@/composables/useImportWizard';

/** Which column each field goes into, or the columns of the new table. */
const state = useImportWizardState();

const sample = (index: number): string => {
    const value = state.inspection.value?.rows[0]?.[index];

    return value === undefined ? '' : value === null ? 'NULL' : value;
};

const columns = computed(() => state.table.value?.columns ?? []);
/** Columns already chosen for another field. */
const taken = computed(() => new Set(Object.values(state.mapping.value).filter((column): column is string => column !== null)));
const keyColumns = computed(() => new Set((state.table.value?.keys[0] ?? []).flat()));
</script>

<template>
    <div class="space-y-3">
        <template v-if="state.target.kind === 'new-table'">
            <label class="block max-w-[320px]">
                <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Table name</span>
                <input v-model="state.newTable.name" type="text" maxlength="64" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="tableName" />
            </label>
            <table class="w-full border-collapse text-[12px]" data-testid="new-columns">
                <thead>
                    <tr class="text-left text-[11.5px] text-fg-muted">
                        <th class="px-1 py-1 font-semibold">Import</th>
                        <th class="px-1 py-1 font-semibold">File field</th>
                        <th class="px-1 py-1 font-semibold">Column</th>
                        <th class="px-1 py-1 font-semibold">Type</th>
                        <th class="px-1 py-1 font-semibold">Key</th>
                        <th class="px-1 py-1 font-semibold">Sample</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(column, index) in state.newTable.columns" :key="column.field" :data-row="column.field">
                        <td class="px-1"><input v-model="column.include" type="checkbox" class="accent-accent" data-field="include" /></td>
                        <td class="max-w-[160px] truncate px-1" :title="column.field">{{ column.field }}</td>
                        <td class="px-1"><input v-model="column.name" type="text" maxlength="64" class="h-6 w-full rounded border border-line bg-surface px-1.5" :disabled="!column.include" data-field="name" /></td>
                        <td class="px-1"><input v-model="column.type" type="text" maxlength="128" class="h-6 w-full rounded border border-line bg-surface px-1.5 font-mono" :disabled="!column.include" data-field="type" /></td>
                        <td class="px-1 text-center"><input v-model="column.primaryKey" type="checkbox" class="accent-accent" :disabled="!column.include" title="Primary key" data-field="primaryKey" /></td>
                        <td class="max-w-[140px] truncate px-1 text-fg-muted">{{ sample(index) }}</td>
                    </tr>
                </tbody>
            </table>

            <div>
                <p class="mb-1 text-[11.5px] font-semibold text-fg-muted">SQL that creates the table</p>
                <p v-if="state.ddlError.value" class="text-danger" role="alert" data-testid="ddl-error">{{ state.ddlError.value }}</p>
                <p v-else-if="!state.ddl.value" class="flex items-center gap-1.5 text-fg-muted" data-testid="ddl-waiting"><LoaderCircle class="size-3.5 animate-spin" /> Making the SQL…</p>
                <pre v-else class="max-h-40 overflow-auto rounded border border-line bg-surface px-2 py-1 font-mono text-[11.5px] whitespace-pre-wrap" data-testid="ddl">{{ state.ddl.value.statements.join(';\n\n') }};</pre>
                <p class="mt-1 text-[11.5px] text-fg-muted">The table is created when the import starts. If no row is imported, it is removed again.</p>
            </div>
        </template>

        <template v-else>
            <table class="w-full border-collapse text-[12px]" data-testid="mapping">
                <thead>
                    <tr class="text-left text-[11.5px] text-fg-muted">
                        <th class="px-1 py-1 font-semibold">File field</th>
                        <th class="px-1 py-1 font-semibold">Type</th>
                        <th class="px-1 py-1 font-semibold">Table column</th>
                        <th class="px-1 py-1 font-semibold">Sample</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(field, index) in state.fields.value" :key="field.name" :data-row="field.name">
                        <td class="max-w-[180px] truncate px-1" :title="field.name">{{ field.name }}</td>
                        <td class="px-1 text-fg-muted">{{ field.type }}</td>
                        <td class="px-1">
                            <select v-model="state.mapping.value[field.name]" class="h-6 w-full rounded border border-line bg-surface px-1" data-field="column">
                                <option :value="null">— skip —</option>
                                <option
                                    v-for="column in columns"
                                    :key="column.name"
                                    :value="column.name"
                                    :disabled="column.generated || (taken.has(column.name) && state.mapping.value[field.name] !== column.name)"
                                >
                                    {{ column.name }}{{ keyColumns.has(column.name) ? ' · key' : '' }}{{ column.generated ? ' · computed' : '' }}
                                </option>
                            </select>
                        </td>
                        <td class="max-w-[160px] truncate px-1 text-fg-muted">{{ sample(index) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="state.missing.value.length > 0" class="text-warning" data-testid="missing">
                These columns need a value and have no default: {{ state.missing.value.join(', ') }}. Choose a field for each of them.
            </p>
            <p class="text-[11.5px] text-fg-muted">Columns without a field take their default value.</p>
        </template>
    </div>
</template>
