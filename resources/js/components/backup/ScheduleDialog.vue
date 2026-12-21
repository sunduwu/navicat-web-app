<script setup lang="ts">
import { CalendarClock, LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import TableChecklist from '@/components/export/TableChecklist.vue';
import { ApiError } from '@/services/http';
import { useBackupsStore, type ScheduleTarget } from '@/stores/backups';
import { useConnectionsStore } from '@/stores/connections';
import type { BackupContent, ScheduleFrequency } from '@/types/backups';
import { CONTENT_LABELS, WEEKDAYS } from '@/utils/backups';

/** A daily or weekly backup of one database (Phase 9B), and how many of them are kept. */
const props = defineProps<{ target: ScheduleTarget }>();
const emit = defineEmits<{ close: [] }>();

const backups = useBackupsStore();
const existing = props.target.schedule;
const connectionName = computed(() => useConnectionsStore().byId(props.target.connectionId)?.name ?? '');
const schema = existing?.tables?.[0]?.schema ?? props.target.schema;
const supportsSchemas = computed(() => useConnectionsStore().byId(props.target.connectionId)?.supportsSchemas ?? false);
/** Tables are chosen within one schema: right-click the schema for that. */
const tablesBlocked = computed(() => (supportsSchemas.value && schema === null ? 'To choose tables, right-click their schema in the explorer.' : null));

const scope = ref<'whole' | 'tables'>(existing?.tables ? 'tables' : 'whole');
const tables = ref<string[]>(existing?.tables?.map((table) => table.name) ?? []);
const content = ref<BackupContent>(existing?.content ?? 'both');
const frequency = ref<ScheduleFrequency>(existing?.frequency ?? 'daily');
const weekday = ref<number>(existing?.weekday ?? 7);
const time = ref(existing?.time ?? '02:00');
const keepLast = ref<string>(existing ? String(existing.keepLast ?? '') : '7');
const keepDays = ref<string>(existing ? String(existing.keepDays ?? '') : '');
const saving = ref(false);
const error = ref<string | null>(null);

/** A whole number in the range, or null for an empty field; NaN when it is neither. */
function count(value: string | number, max: number): number | null {
    const text = String(value).trim();

    if (text === '') {
        return null;
    }

    const number = Number(text);

    return Number.isInteger(number) && number >= 1 && number <= max ? number : Number.NaN;
}

const lastCount = computed(() => count(keepLast.value, 365));
const daysCount = computed(() => count(keepDays.value, 3650));

const problem = computed(() => {
    if (scope.value === 'tables' && tables.value.length === 0) {
        return 'Choose at least one table.';
    }
    if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(time.value)) {
        return 'Choose the time of day.';
    }
    if (Number.isNaN(lastCount.value) || Number.isNaN(daysCount.value)) {
        return 'Keep 1 to 365 backups, and 1 to 3650 days.';
    }

    return lastCount.value === null && daysCount.value === null ? 'Keep the last few backups, or keep them for some days (or both).' : null;
});

async function save(): Promise<void> {
    if (saving.value || problem.value) {
        return;
    }

    saving.value = true;
    error.value = null;

    try {
        await backups.saveSchedule(props.target, {
            database: props.target.database,
            tables: scope.value === 'tables' ? tables.value.map((name) => ({ schema, name })) : null,
            content: content.value,
            frequency: frequency.value,
            weekday: frequency.value === 'weekly' ? Number(weekday.value) : null,
            time: time.value,
            keep_last: lastCount.value,
            keep_days: daysCount.value,
        });
        emit('close');
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = Object.values(apiError?.fieldErrors ?? {})[0]?.[0] ?? apiError?.message ?? 'The schedule could not be saved.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!saving && emit('close')" @mousedown.self="!saving && emit('close')">
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="schedule-title"
            class="flex max-h-[85vh] w-full max-w-[520px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="schedule-dialog"
            novalidate
            @submit.prevent="save"
        >
            <div class="flex items-start gap-2 border-b border-line px-4 py-3">
                <CalendarClock class="mt-0.5 size-4 shrink-0 text-fg-muted" />
                <div class="min-w-0">
                    <h2 id="schedule-title" class="truncate text-[13px] font-semibold">{{ existing ? 'Edit backup schedule' : 'New backup schedule' }}</h2>
                    <p class="mt-0.5 truncate text-[12px] text-fg-muted">{{ [connectionName, target.database].filter(Boolean).join(' · ') }}</p>
                </div>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <div class="grid grid-cols-3 gap-2">
                    <label>
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Every</span>
                        <select v-model="frequency" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="frequency">
                            <option value="daily">Day</option>
                            <option value="weekly">Week</option>
                        </select>
                    </label>
                    <label v-if="frequency === 'weekly'">
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">On</span>
                        <select v-model.number="weekday" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="weekday">
                            <option v-for="(day, index) in WEEKDAYS" :key="day" :value="index + 1">{{ day }}</option>
                        </select>
                    </label>
                    <label>
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">At</span>
                        <input v-model="time" type="time" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="time" />
                    </label>
                </div>
                <p class="-mt-1 text-[11.5px] text-fg-muted">The time is the server’s. A run that was missed while the server was down runs once when it is back.</p>

                <fieldset>
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Keep</legend>
                    <div class="grid grid-cols-2 gap-2">
                        <label>
                            <span class="mb-1 block text-[11.5px] text-fg-muted">The last … backups</span>
                            <input v-model="keepLast" type="number" min="1" max="365" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="keepLast" />
                        </label>
                        <label>
                            <span class="mb-1 block text-[11.5px] text-fg-muted">Backups for … days</span>
                            <input v-model="keepDays" type="number" min="1" max="3650" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="keepDays" />
                        </label>
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">What</legend>
                    <label class="flex items-center gap-2 py-0.5"><input v-model="scope" type="radio" value="whole" class="accent-accent" data-scope="whole" /> Whole database</label>
                    <label class="flex items-center gap-2 py-0.5" :class="tablesBlocked ? 'text-fg-subtle' : ''" :title="tablesBlocked ?? undefined"><input v-model="scope" type="radio" value="tables" :disabled="tablesBlocked !== null" class="accent-accent" data-scope="tables" /> Chosen tables</label>
                </fieldset>
                <TableChecklist v-if="scope === 'tables'" v-model="tables" tables-only keep-chosen :connection-id="target.connectionId" :database="target.database" :schema="schema" />

                <fieldset>
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Content</legend>
                    <label v-for="(label, value) in CONTENT_LABELS" :key="value" class="flex items-center gap-2 py-0.5">
                        <input v-model="content" type="radio" :value="value" class="accent-accent" :data-content="value" /> {{ label }}
                    </label>
                </fieldset>

                <p v-if="error" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span class="min-w-0 break-words">{{ error }}</span>
                </p>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <span v-if="problem" class="mr-auto text-[11.5px] text-fg-muted">{{ problem }}</span>
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="saving" @click="emit('close')">Cancel</button>
                <button
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    :disabled="saving || problem !== null"
                    data-testid="save-schedule"
                >
                    <LoaderCircle v-if="saving" class="size-3.5 animate-spin" /> Save
                </button>
            </div>
        </form>
    </div>
</template>
