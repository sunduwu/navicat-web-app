<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { useImportWizardState } from '@/composables/useImportWizard';

/** How the file is read, and what the worker found in its first rows. */
const state = useImportWizardState();

function changed(): void {
    void state.read();
}
</script>

<template>
    <div class="space-y-3">
        <div v-if="['csv', 'txt', 'xlsx'].includes(state.format.value)" class="grid grid-cols-3 gap-x-3 gap-y-2">
            <label v-if="state.format.value === 'csv'" class="block">
                <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Delimiter</span>
                <select v-model="state.reader.delimiter" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="delimiter" @change="changed">
                    <option value=",">Comma (,)</option>
                    <option value=";">Semicolon (;)</option>
                    <option :value="'\t'">Tab</option>
                    <option value="|">Pipe (|)</option>
                </select>
            </label>
            <label v-if="state.format.value !== 'xlsx'" class="block">
                <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Encoding</span>
                <select v-model="state.reader.encoding" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="encoding" @change="changed">
                    <option value="utf-8">UTF-8</option>
                    <option value="utf-16le">UTF-16LE</option>
                    <option value="windows-1252">Windows-1252</option>
                </select>
            </label>
            <label v-if="state.format.value === 'xlsx' && (state.inspection.value?.sheets.length ?? 0) > 1" class="block">
                <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Sheet</span>
                <select v-model="state.reader.sheet" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="sheet" @change="changed">
                    <option :value="null">First sheet</option>
                    <option v-for="sheet in state.inspection.value?.sheets" :key="sheet" :value="sheet">{{ sheet }}</option>
                </select>
            </label>
            <label v-if="state.format.value === 'csv'" class="block">
                <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Text for NULL</span>
                <input v-model="state.reader.nullText" type="text" maxlength="32" class="h-7 w-full rounded border border-line bg-surface px-2" placeholder="Empty" data-field="nullText" @change="changed" />
            </label>
            <label class="col-span-3 flex items-center gap-1.5">
                <input v-model="state.reader.header" type="checkbox" class="accent-accent" data-field="header" @change="changed" /> The first row has the field names
            </label>
            <label v-if="state.format.value === 'csv'" class="col-span-3 flex items-start gap-1.5">
                <input v-model="state.reader.undoFormulaProtection" type="checkbox" class="mt-0.5 accent-accent" data-field="undoFormulaProtection" @change="changed" />
                <span>
                    Remove the ' added to protect from spreadsheet formulas
                    <span class="block text-[11.5px] text-fg-muted">For a file exported with that protection on: text that starts with '= '+ '- '@ loses its '.</span>
                </span>
            </label>
        </div>

        <p v-if="state.reading.value" class="flex items-center gap-1.5 text-fg-muted" data-testid="reading"><LoaderCircle class="size-3.5 animate-spin" /> Reading the file…</p>
        <p v-else-if="state.inspection.value?.error" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert" data-testid="inspection-error">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
            <span class="min-w-0 break-words">{{ state.inspection.value.error.message }}</span>
        </p>

        <div v-if="state.inspection.value && !state.inspection.value.error && state.fields.value.length > 0" class="max-h-[300px] overflow-auto rounded border border-line" data-testid="preview">
            <table class="w-full border-collapse text-[12px]">
                <thead class="sticky top-0 bg-surface-2">
                    <tr>
                        <th v-for="field in state.fields.value" :key="field.name" class="border-b border-line px-2 py-1 text-left font-semibold whitespace-nowrap">
                            {{ field.name }} <span class="font-normal text-fg-subtle">{{ field.type }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, index) in state.inspection.value.rows" :key="index" class="odd:bg-surface">
                        <td v-for="(value, column) in row" :key="column" class="max-w-[220px] truncate px-2 py-0.5" :title="value ?? 'NULL'">
                            <span v-if="value === null" class="text-fg-subtle italic">NULL</span>
                            <template v-else>{{ value }}</template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="(state.inspection.value?.badRows.length ?? 0) > 0" class="space-y-1" data-testid="sample-bad-rows">
            <p class="text-[11.5px] font-semibold text-warning">Rows that cannot be read, among the first 1,000:</p>
            <ul class="max-h-24 overflow-auto text-[11.5px] text-fg-muted">
                <li v-for="bad in state.inspection.value?.badRows" :key="bad.position">{{ state.item.value?.positionName ?? 'line' }} {{ bad.position }}: {{ bad.reason }}</li>
            </ul>
        </div>
    </div>
</template>
