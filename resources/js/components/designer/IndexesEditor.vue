<script setup lang="ts">
import { Lock, Plus } from 'lucide-vue-next';
import { computed } from 'vue';
import ColumnListInput from '@/components/designer/ColumnListInput.vue';
import type { TableDesigner } from '@/composables/useTableDesigner';
import type { IndexKind, SchemaEditorInfo } from '@/types/schema';

const props = defineProps<{ designer: TableDesigner; info: SchemaEditorInfo }>();

const model = computed(() => props.designer.model);
const columnNames = computed(() => model.value.columns.map((column) => column.name));
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <div class="min-h-0 flex-1 overflow-auto">
            <p v-if="model.indexes.length === 0" class="px-4 py-6 text-center text-[12.5px] text-fg-muted">No indexes besides the primary key.</p>
            <table v-else class="w-full border-collapse text-left text-[12.5px]" data-testid="designer-indexes">
                <thead class="sticky top-0 z-10 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Name</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Columns</th>
                        <th class="border-b border-line px-2 py-1.5 font-semibold">Kind</th>
                        <th v-if="info.indexMethods.length > 0" class="border-b border-line px-2 py-1.5 font-semibold">Method</th>
                        <th class="w-8 border-b border-line px-2 py-1.5"><span class="sr-only">Remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(index, position) in model.indexes" :key="position" class="hover:bg-surface-2">
                        <td class="border-b border-line px-2 py-1">
                            <div class="flex items-center gap-1.5">
                                <Lock v-if="index.lockReason" class="size-3 shrink-0 text-fg-muted" :aria-label="index.lockReason" :title="index.lockReason" />
                                <input
                                    class="h-6 w-full min-w-32 rounded border border-line bg-surface px-1.5 disabled:opacity-60"
                                    data-testid="index-name"
                                    :value="index.name"
                                    :disabled="index.lockReason !== null"
                                    :aria-label="`Name of index ${position + 1}`"
                                    @input="designer.rename('index', position, ($event.target as HTMLInputElement).value)"
                                />
                            </div>
                            <p v-if="index.definition" class="mt-0.5 truncate font-mono text-[11px] text-fg-muted" :title="index.definition">{{ index.definition }}</p>
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <ColumnListInput
                                :model-value="index.columns"
                                :options="columnNames"
                                :disabled="index.lockReason !== null"
                                :label="`columns of ${index.name}`"
                                @update:model-value="designer.updateIndex(position, { columns: $event })"
                            />
                        </td>
                        <td class="border-b border-line px-2 py-1">
                            <select
                                class="h-6 rounded border border-line bg-surface px-1 text-[12px] disabled:opacity-60"
                                :value="index.kind"
                                :disabled="index.lockReason !== null"
                                :aria-label="`Kind of ${index.name}`"
                                @change="designer.updateIndex(position, { kind: ($event.target as HTMLSelectElement).value as IndexKind })"
                            >
                                <option value="index">Index</option>
                                <option value="unique">Unique</option>
                            </select>
                        </td>
                        <td v-if="info.indexMethods.length > 0" class="border-b border-line px-2 py-1">
                            <select
                                class="h-6 rounded border border-line bg-surface px-1 text-[12px] disabled:opacity-60"
                                :value="index.method ?? ''"
                                :disabled="index.lockReason !== null"
                                :aria-label="`Method of ${index.name}`"
                                @change="designer.updateIndex(position, { method: ($event.target as HTMLSelectElement).value || null })"
                            >
                                <option value="">default</option>
                                <option v-for="method in info.indexMethods" :key="method" :value="method">{{ method }}</option>
                            </select>
                        </td>
                        <td class="border-b border-line px-2 py-1 text-center">
                            <button
                                type="button"
                                class="rounded px-1 text-fg-subtle hover:bg-hover hover:text-danger"
                                :aria-label="`Remove index ${index.name}`"
                                :title="`Remove index ${index.name}`"
                                @click="designer.removeIndex(position)"
                            >
                                −
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="flex shrink-0 items-center gap-1 border-t border-line px-3 py-1.5 text-[12px]">
            <button type="button" class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover" data-testid="add-index" @click="designer.addIndex()">
                <Plus class="size-3.5" /> Add Index
            </button>
        </div>
    </div>
</template>
