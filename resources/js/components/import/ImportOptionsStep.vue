<script setup lang="ts">
import { LoaderCircle } from 'lucide-vue-next';
import { useImportWizardState } from '@/composables/useImportWizard';

/** How rows are written, or (an SQL file) what running it does. */
const state = useImportWizardState();
</script>

<template>
    <div v-if="state.step.value === 'sql'" class="space-y-3" data-testid="sql-page">
        <p v-if="!state.inspection.value" class="flex items-center gap-1.5 text-fg-muted"><LoaderCircle class="size-3.5 animate-spin" /> Reading the file…</p>
        <template v-else-if="!state.inspection.value.error">
            <ul class="list-disc space-y-1 pl-5" data-testid="sql-warnings">
                <li>The statements run one at a time, in order, as they are in the file.</li>
                <li>The import stops at the first statement that fails. The statements before it stay done, except those in a transaction the file left open: it is rolled back.</li>
                <li>Nothing is wrapped around the file: its own BEGIN and COMMIT are respected.</li>
            </ul>
            <div>
                <p class="mb-1 text-[11.5px] font-semibold text-fg-muted">First statements</p>
                <ol class="max-h-56 space-y-1 overflow-auto rounded border border-line bg-surface px-2 py-1 font-mono text-[11.5px]">
                    <li v-for="statement in state.inspection.value.statements" :key="statement.line" class="truncate" :title="statement.text">
                        <span class="text-fg-subtle">{{ statement.line }}:</span> {{ statement.text }}
                    </li>
                </ol>
            </div>
        </template>
    </div>

    <div v-else class="space-y-3">
        <fieldset v-if="state.target.kind === 'table'">
            <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Rows already in the table</legend>
            <template v-if="state.usableKeys.value.length > 0">
                <div class="flex flex-wrap gap-x-4 gap-y-1">
                    <label class="flex items-center gap-1.5"><input v-model="state.choices.duplicates" type="radio" value="report" class="accent-accent" data-duplicates="report" /> Report as a bad row</label>
                    <label class="flex items-center gap-1.5"><input v-model="state.choices.duplicates" type="radio" value="keep" class="accent-accent" data-duplicates="keep" /> Keep the existing row</label>
                    <label class="flex items-center gap-1.5"><input v-model="state.choices.duplicates" type="radio" value="update" class="accent-accent" data-duplicates="update" /> Update the existing row</label>
                </div>
                <label v-if="state.choices.duplicates !== 'report' && state.usableKeys.value.length > 1" class="mt-2 block max-w-[320px]">
                    <span class="mb-1 block text-[11.5px] text-fg-muted">Found by</span>
                    <select v-model="state.choices.key" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="key">
                        <option v-for="(key, index) in state.usableKeys.value" :key="key.join(',')" :value="index">{{ key.join(', ') }}</option>
                    </select>
                </label>
                <p v-if="state.choices.duplicates !== 'report' && state.decidesByAnyKey.value" class="mt-1 text-[11.5px] text-fg-muted" data-testid="mysql-note">
                    MySQL and MariaDB find the existing row by any unique key of the table, not only by this one.
                </p>
            </template>
            <p v-else class="text-[11.5px] text-fg-muted" data-testid="no-key">
                A row whose key is already in the table is reported as a bad row. To keep or update such rows, choose a field for every column of the primary key or of a unique key.
            </p>
        </fieldset>

        <fieldset>
            <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Bad rows</legend>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <label class="flex items-center gap-1.5"><input v-model="state.choices.badRows" type="radio" value="stop" class="accent-accent" data-bad-rows="stop" /> Import nothing</label>
                <label class="flex items-center gap-1.5"><input v-model="state.choices.badRows" type="radio" value="skip" class="accent-accent" data-bad-rows="skip" /> Skip them</label>
                <label v-if="state.choices.badRows === 'skip'" class="flex items-center gap-1.5">
                    up to
                    <input v-model.number="state.choices.maxBadRows" type="number" min="1" max="100000" class="h-7 w-24 rounded border border-line bg-surface px-2" data-field="maxBadRows" />
                    rows
                </label>
            </div>
            <p class="mt-1 text-[11.5px] text-fg-muted">The rows that could not be imported are listed afterwards, and can be downloaded.</p>
        </fieldset>

        <label class="block max-w-[260px]">
            <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Dates in the file</span>
            <select v-model="state.choices.dateOrder" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="dateOrder">
                <option value="iso">Year-month-day (2024-02-29)</option>
                <option value="dmy">Day/month/year (29/02/2024)</option>
                <option value="mdy">Month/day/year (02/29/2024)</option>
            </select>
        </label>

        <label v-if="state.noRollback.value" class="flex items-start gap-1.5 rounded bg-warning/10 px-3 py-2" data-testid="no-rollback">
            <input v-model="state.choices.acceptNoRollback" type="checkbox" class="mt-0.5 accent-accent" data-field="acceptNoRollback" />
            <span>
                This table cannot undo the rows written: its engine has no transactions. If the import fails, the rows written so far stay in the table.
            </span>
        </label>
    </div>
</template>
