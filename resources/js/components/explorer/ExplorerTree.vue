<script setup lang="ts">
import { ChevronRight, LoaderCircle, Share2, TriangleAlert } from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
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

/**
 * Rows are rendered virtually: only the rows in (and near) the viewport are in the DOM,
 * so a database with tens of thousands of tables stays responsive (CLAUDE.md §5, §17).
 * Every row has the same fixed height.
 */
const ROW_HEIGHT = 22;
const OVERSCAN = 12;
/** Rendered even before the viewport has been measured (and in jsdom). */
const MIN_RENDERED = 60;

const container = ref<HTMLElement | null>(null);
const scrollTop = ref(0);
const viewportHeight = ref(0);
let resizeObserver: ResizeObserver | null = null;

onMounted(() => {
    viewportHeight.value = container.value?.clientHeight ?? 0;

    if (typeof ResizeObserver !== 'undefined' && container.value) {
        resizeObserver = new ResizeObserver(() => {
            viewportHeight.value = container.value?.clientHeight ?? 0;
        });
        resizeObserver.observe(container.value);
    }
});

onBeforeUnmount(() => resizeObserver?.disconnect());

const range = computed(() => {
    const visible = Math.max(Math.ceil(viewportHeight.value / ROW_HEIGHT) + 1, MIN_RENDERED);
    const start = Math.max(0, Math.floor(scrollTop.value / ROW_HEIGHT) - OVERSCAN);

    return { start, end: Math.min(props.rows.length, start + visible + OVERSCAN * 2) };
});

const renderedRows = computed(() => props.rows.slice(range.value.start, range.value.end));

/** Roving tabindex: the selected row, or the first rendered one when it is scrolled away. */
const focusableId = computed(() =>
    renderedRows.value.some((row) => row.node.id === props.selectedId) ? props.selectedId : (renderedRows.value[0]?.node.id ?? null),
);

function onScroll(): void {
    scrollTop.value = container.value?.scrollTop ?? 0;
}

/** Scroll the row at `index` into view (it may not be rendered yet). */
function revealIndex(index: number): void {
    const element = container.value;

    if (!element || index < 0) {
        return;
    }

    const top = index * ROW_HEIGHT;
    const height = element.clientHeight;

    if (top < element.scrollTop) {
        element.scrollTop = top;
    } else if (height > 0 && top + ROW_HEIGHT > element.scrollTop + height) {
        element.scrollTop = top + ROW_HEIGHT - height;
    }

    scrollTop.value = element.scrollTop;
}

async function focusRow(id: string): Promise<void> {
    revealIndex(props.rows.findIndex((row) => row.node.id === id));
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
    <div ref="container" role="tree" aria-label="Database objects" class="h-full overflow-auto select-none" @keydown="onKeydown" @scroll.passive="onScroll">
        <div class="relative" :style="{ height: `${rows.length * ROW_HEIGHT}px` }">
        <div class="absolute inset-x-0 top-0" :style="{ transform: `translateY(${range.start * ROW_HEIGHT}px)` }">
        <div
            v-for="row in renderedRows"
            :key="row.node.id"
            role="treeitem"
            :aria-level="row.depth + 1"
            :aria-expanded="row.node.expandable ? row.expanded : undefined"
            :aria-selected="row.node.id === selectedId"
            :tabindex="row.node.id === focusableId ? 0 : -1"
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
            <span class="truncate" :class="row.node.muted ? 'opacity-60' : ''" :title="row.node.title">{{ row.node.label }}</span>
            <Share2 v-if="row.node.shared" data-testid="shared-mark" class="ml-1 size-3 shrink-0 text-fg-muted" aria-label="Shared with you" />
            <span v-if="row.node.detail" class="ml-1 min-w-0 shrink-[100] truncate text-[11px] opacity-60">{{ row.node.detail }}</span>
            <span v-if="row.error" class="ml-auto flex shrink-0 items-center" :title="row.error" :aria-label="`Error: ${row.error}`">
                <TriangleAlert class="size-3.5 text-danger" />
            </span>
        </div>
        </div>
        </div>
    </div>
</template>
