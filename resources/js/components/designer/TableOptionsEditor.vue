<script setup lang="ts">
import { computed } from 'vue';
import type { TableDesigner } from '@/composables/useTableDesigner';
import type { ReferencingForeignKey, SchemaEditorInfo, TableOption } from '@/types/schema';

const props = defineProps<{ designer: TableDesigner; info: SchemaEditorInfo; referencedBy: ReferencingForeignKey[] }>();

const model = computed(() => props.designer.model);
const labels: Record<TableOption, string> = { comment: 'Comment', engine: 'Storage engine', charset: 'Default character set', collation: 'Default collation' };
</script>

<template>
    <div class="min-h-0 flex-1 overflow-auto px-4 py-3 text-[12.5px]" data-testid="designer-options">
        <p v-if="info.tableOptions.length === 0" class="text-fg-muted">This engine has no table options to edit here.</p>
        <div class="grid max-w-xl grid-cols-[10rem_1fr] items-center gap-x-3 gap-y-2">
            <template v-for="option in info.tableOptions" :key="option">
                <label :for="`table-option-${option}`" class="text-fg-muted">{{ labels[option] }}</label>
                <input
                    :id="`table-option-${option}`"
                    class="h-7 rounded border border-line bg-surface px-2"
                    :class="option === 'comment' ? '' : 'font-mono text-[12px]'"
                    :value="model.options[option] ?? ''"
                    @input="model.options[option] = ($event.target as HTMLInputElement).value || null"
                />
            </template>
        </div>
        <div v-if="referencedBy.length > 0" class="mt-5 max-w-xl" data-testid="referenced-by">
            <h3 class="mb-1 text-[11.5px] font-semibold text-fg-muted">Referenced by</h3>
            <ul class="space-y-0.5 font-mono text-[12px]">
                <li v-for="key in referencedBy" :key="`${key.schema}.${key.table}.${key.name}`">
                    {{ key.schema ? `${key.schema}.` : '' }}{{ key.table }}.{{ key.name }} → ({{ key.columns.join(', ') }})
                </li>
            </ul>
        </div>
        <div v-if="model.checkConstraints.length > 0" class="mt-5 max-w-xl">
            <h3 class="mb-1 text-[11.5px] font-semibold text-fg-muted">Check constraints (read-only)</h3>
            <ul class="space-y-0.5 font-mono text-[12px]">
                <li v-for="check in model.checkConstraints" :key="check">{{ check }}</li>
            </ul>
        </div>
    </div>
</template>
