<script setup lang="ts">
import { LoaderCircle, Search } from 'lucide-vue-next';
import { computed, onMounted, ref, shallowRef } from 'vue';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import type { ObjectMeta } from '@/types/explorer';
import { formatRowEstimate } from '@/utils/explorerNodes';

/** The tables and views of a database or schema to export. Tables are chosen at first, views not. */
const props = defineProps<{
    connectionId: number;
    database: string;
    schema: string | null;
    /** Backups (Phase 9B): tables only, no views. */
    tablesOnly?: boolean;
    /** Keep the names already chosen (editing a backup schedule) instead of choosing every table. */
    keepChosen?: boolean;
}>();

/** The chosen names, in the order of the list. */
const selected = defineModel<string[]>({ required: true });

const objects = shallowRef<ObjectMeta[] | null>(null);
const error = ref<string | null>(null);
const search = ref('');

const shown = computed(() => {
    const text = search.value.trim().toLowerCase();

    return (objects.value ?? []).filter((object) => object.name.toLowerCase().includes(text));
});
const chosen = computed(() => new Set(selected.value));

function choose(names: Set<string>): void {
    selected.value = (objects.value ?? []).map((object) => object.name).filter((name) => names.has(name));
}

function toggle(name: string, on: boolean): void {
    const names = new Set(chosen.value);
    names[on ? 'add' : 'delete'](name);
    choose(names);
}

/** All or none of the shown ones; those hidden by the search stay as they are. */
function setShown(on: boolean): void {
    const names = new Set(chosen.value);
    shown.value.forEach((object) => names[on ? 'add' : 'delete'](object.name));
    choose(names);
}

onMounted(async () => {
    try {
        const found = await explorerApi.objects(props.connectionId, props.database, props.schema);
        objects.value = props.tablesOnly ? found.filter((object) => object.kind === 'table') : found;
        choose(props.keepChosen ? new Set(selected.value) : new Set(objects.value.filter((object) => object.kind === 'table').map((object) => object.name)));
    } catch (caught) {
        error.value = caught instanceof ApiError ? caught.message : 'Could not read the tables.';
    }
});
</script>

<template>
    <div>
        <div class="mb-1 flex items-center gap-2 text-[11.5px]">
            <span class="font-semibold text-fg-muted">Tables</span>
            <span v-if="objects" class="text-fg-subtle">{{ selected.length }} of {{ objects.length }} selected</span>
            <span class="ml-auto flex gap-2">
                <button type="button" class="text-accent hover:underline" data-testid="tables-all" @click="setShown(true)">All</button>
                <button type="button" class="text-accent hover:underline" data-testid="tables-none" @click="setShown(false)">None</button>
            </span>
        </div>

        <p v-if="error" class="rounded bg-danger/10 px-3 py-2 text-danger" role="alert">{{ error }}</p>
        <p v-else-if="!objects" class="flex items-center gap-1.5 text-fg-muted"><LoaderCircle class="size-3.5 animate-spin" /> Reading the tables…</p>
        <template v-else>
            <label class="relative block">
                <span class="sr-only">Find a table</span>
                <Search class="pointer-events-none absolute top-1/2 left-2 size-3 -translate-y-1/2 text-fg-subtle" />
                <input
                    v-model="search"
                    type="text"
                    class="h-6 w-full rounded-t border border-line bg-surface pl-6.5 text-[12px]"
                    placeholder="Find a table"
                    data-testid="tables-search"
                    @keydown.enter.prevent
                />
            </label>
            <div class="h-48 overflow-auto rounded-b border border-t-0 border-line bg-surface py-1">
                <label v-for="object in shown" :key="object.name" class="flex items-center gap-2 px-2 py-0.5 hover:bg-hover">
                    <input
                        type="checkbox"
                        class="accent-accent"
                        :checked="chosen.has(object.name)"
                        :data-table="object.name"
                        @change="toggle(object.name, ($event.target as HTMLInputElement).checked)"
                    />
                    <span class="min-w-0 truncate" :title="object.name">{{ object.name }}</span>
                    <span class="ml-auto shrink-0 text-[11px] text-fg-subtle">{{ object.kind === 'table' ? formatRowEstimate(object.rowEstimate ?? null) : 'view' }}</span>
                </label>
                <p v-if="shown.length === 0" class="px-2 py-1 text-fg-muted">{{ objects.length === 0 ? 'There are no tables here.' : 'No table matches.' }}</p>
            </div>
        </template>
    </div>
</template>
