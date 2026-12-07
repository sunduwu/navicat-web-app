<script setup lang="ts">
import { ChevronRight, LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { nextTick, ref } from 'vue';
import ExplorerNodeIcon from '@/components/explorer/ExplorerNodeIcon.vue';
import type { ExplorerNode, ExplorerRow } from '@/types/explorer';

const props = defineProps<{
    rows: ExplorerRow[];
    selectedId: string | null;
}>();

const emit = defineEmits<{
    select: [node: ExplorerNode];
    toggle: [node: ExplorerNode];
    expand: [node: ExplorerNode];
    collapse: [node: ExplorerNode];
    /** Double-click / Enter: open the object in a workspace tab. */
    open: [node: ExplorerNode];
    contextmenu: [event: MouseEvent, node: ExplorerNode];
}>();

const container = ref<HTMLElement | null>(null);

async function focusRow(id: string): Promise<void> {
    await nextTick();
    container.value?.querySelector<HTMLElement>(`[data-node-id="${CSS.escape(id)}"]`)?.focus();
}

function onKeydown(event: KeyboardEvent): void {
    const index = props.rows.findIndex((row) => row.node.id === props.selectedId);
    const row = props.rows[index];

    const selectAt = (target: number): void => {
        const next = props.rows[Math.max(0, Math.min(props.rows.length - 1, target))];

        if (next) {
            emit('select', next.node);
            void focusRow(next.node.id);
        }
    };

    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            selectAt(index + 1);
            break;
        case 'ArrowUp':
            event.preventDefault();
            selectAt(index === -1 ? 0 : index - 1);
            break;
        case 'Home':
            event.preventDefault();
            selectAt(0);
            break;
        case 'End':
            event.preventDefault();
            selectAt(props.rows.length - 1);
            break;
        case 'ArrowRight':
            event.preventDefault();

            if (row?.node.expandable && !row.expanded) {
                emit('expand', row.node);
            } else if (row?.expanded) {
                selectAt(index + 1);
            }

            break;
        case 'ArrowLeft':
            event.preventDefault();

            if (row?.expanded) {
                emit('collapse', row.node);
            } else if (row?.parentId) {
                const parentIndex = props.rows.findIndex((candidate) => candidate.node.id === row.parentId);
                selectAt(parentIndex);
            }

            break;
        case 'Enter':
            if (row) {
                event.preventDefault();
                emit('open', row.node);
            }

            break;
    }
}
</script>

<template>
    <div ref="container" role="tree" aria-label="Database objects" class="py-0.5" @keydown="onKeydown">
        <div
            v-for="row in rows"
            :key="row.node.id"
            role="treeitem"
            :aria-level="row.depth + 1"
            :aria-expanded="row.node.expandable ? row.expanded : undefined"
            :aria-selected="row.node.id === selectedId"
            :tabindex="row.node.id === selectedId || (selectedId === null && row === rows[0]) ? 0 : -1"
            :data-node-id="row.node.id"
            class="group flex h-[22px] cursor-default items-center gap-1 pr-2 whitespace-nowrap outline-none"
            :class="
                row.node.id === selectedId
                    ? 'bg-selected focus:bg-accent focus:text-accent-fg'
                    : 'hover:bg-hover focus-visible:bg-hover'
            "
            :style="{ paddingLeft: `${row.depth * 14 + 4}px` }"
            @click="emit('select', row.node)"
            @dblclick="row.node.expandable ? emit('toggle', row.node) : emit('open', row.node)"
            @contextmenu="emit('select', row.node), emit('contextmenu', $event, row.node)"
        >
            <button
                v-if="row.node.expandable"
                type="button"
                tabindex="-1"
                class="grid size-4 shrink-0 place-items-center rounded-sm hover:bg-black/10"
                :aria-label="row.expanded ? 'Collapse' : 'Expand'"
                @click.stop="emit('toggle', row.node)"
            >
                <LoaderCircle v-if="row.loading" class="size-3 animate-spin" />
                <ChevronRight v-else class="size-3 transition-transform" :class="row.expanded ? 'rotate-90' : ''" />
            </button>
            <span v-else class="w-4 shrink-0" />
            <span class="relative shrink-0">
                <ExplorerNodeIcon :node="row.node" :expanded="row.expanded" />
                <span
                    v-if="row.node.status && row.node.status !== 'disconnected'"
                    class="absolute -right-0.5 -bottom-0.5 size-[7px] rounded-full border border-surface"
                    :class="{
                        'bg-success': row.node.status === 'connected',
                        'animate-pulse bg-warning': row.node.status === 'busy',
                        'bg-danger': row.node.status === 'error',
                    }"
                    :data-status="row.node.status"
                />
            </span>
            <span class="truncate" :title="row.node.title">{{ row.node.label }}</span>
            <span v-if="row.node.detail" class="ml-1 truncate text-[11px] opacity-60">{{ row.node.detail }}</span>
            <TriangleAlert v-if="row.error" class="ml-auto size-3.5 shrink-0 text-danger" :title="row.error" />
        </div>
    </div>
</template>
