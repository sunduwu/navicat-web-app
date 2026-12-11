<script setup lang="ts">
import { Plus } from 'lucide-vue-next';
import { computed } from 'vue';
import ColumnListInput from '@/components/designer/ColumnListInput.vue';
import type { TableDesigner } from '@/composables/useTableDesigner';
import type { SchemaEditorInfo } from '@/types/schema';

const props = defineProps<{ designer: TableDesigner; info: SchemaEditorInfo; supportsSchemas: boolean }>();

const model = computed(() => props.designer.model);
const columnNames = computed(() => model.value.columns.map((column) => column.name));
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <div class="min-h-0 flex-1 overflow-auto">
            <p v-if="model.foreignKeys.length === 0" class="px-4 py-6 text-center text-[12.5px] text-fg-muted">This table has no foreign keys.</p>
            <table v-else class="w-full border-collapse text-left text-[12.5px]" data-testid="designer-foreign-keys">
                <thead class="sticky top-0 z-10 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Name</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Columns</th>
                        <th v-if="supportsSchemas" class="border-b border-line px-2 py-1.5 font-semibold">Ref. schema</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Ref. table</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Ref. columns</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">On update</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">On delete</th>
                        <th class="w-8 border-b border-line px-2 py-1.5"><span class="sr-only">Remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(key, position) in model.foreignKeys" :key="position" class="hover:bg-surface-2">
                        <td class="border-b border-line px-2 py-1">
                            <input
                                class="h-6 w-full min-w-32 rounded border border-line bg-surface px-1.5"
                                data-testid="foreign-key-name"
                                :value="key.name"
                                :aria-label="`Name of foreign key ${position + 1}`"
                                @input="designer.rename('foreignKey', position, ($event.target as HTMLInputElement).value)"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <ColumnListInput
                                :model-value="key.columns"
                                :options="columnNames"
                                :label="`columns of ${key.name}`"
                                @update:model-value="designer.updateForeignKey(position, { columns: $event })"
                            />
                        </td>
                        <td v-if="supportsSchemas" class="border-b border-line px-2 py-1">
                            <input
                                class="h-6 w-24 rounded border border-line bg-surface px-1.5"
                                :value="key.referencedSchema ?? ''"
                                :aria-label="`Referenced schema of ${key.name}`"
                                @input="designer.updateForeignKey(position, { referencedSchema: ($event.target as HTMLInputElement).value || null })"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <input
                                class="h-6 w-full min-w-28 rounded border border-line bg-surface px-1.5"
                                :value="key.referencedTable"
                                :aria-label="`Referenced table of ${key.name}`"
                                @input="designer.updateForeignKey(position, { referencedTable: ($event.target as HTMLInputElement).value })"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <ColumnListInput
                                free
                                :model-value="key.referencedColumns"
                                :options="key.referencedTable === model.name ? columnNames : []"
                                :label="`referenced columns of ${key.name}`"
                                @update:model-value="designer.updateForeignKey(position, { referencedColumns: $event })"
                            />
                        </td>
                        <td v-for="event in ['onUpdate', 'onDelete'] as const" :key="event" class="border-b border-line px-2 py-1">
                            <select
                                class="h-6 rounded border border-line bg-surface px-1 text-[12px]"
                                :value="key[event] ?? 'NO ACTION'"
                                :aria-label="`${event === 'onUpdate' ? 'On update' : 'On delete'} rule of ${key.name}`"
                                @change="designer.updateForeignKey(position, { [event]: ($event.target as HTMLSelectElement).value })"
                            >
                                <option v-for="action in info.referentialActions" :key="action" :value="action">{{ action }}</option>
                            </select>
                        </td>
                        <td class="border-b border-line px-2 py-1 text-center">
                            <button
                                type="button"
                                class="rounded px-1 text-fg-subtle hover:bg-hover hover:text-danger"
                                :aria-label="`Remove foreign key ${key.name}`"
                                :title="`Remove foreign key ${key.name}`"
                                @click="designer.removeForeignKey(position)"
                            >
                                −
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="flex shrink-0 items-center gap-1 border-t border-line px-3 py-1.5 text-[12px]">
            <button type="button" class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover" data-testid="add-foreign-key" @click="designer.addForeignKey()">
                <Plus class="size-3.5" /> Add Foreign Key
            </button>
        </div>
    </div>
</template>
