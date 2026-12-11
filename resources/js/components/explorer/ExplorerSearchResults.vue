<script setup lang="ts">
import { LoaderCircle, TriangleAlert, X } from 'lucide-vue-next';
import ExplorerNodeIcon from '@/components/explorer/ExplorerNodeIcon.vue';
import type { ExplorerNodeKind, SearchHit } from '@/types/explorer';
import { TYPE_LABELS } from '@/utils/explorerNodes';

/**
 * Results of a server-side object search in one database (all schemas, every object
 * kind), including objects the lazily-loaded tree has not fetched yet.
 */
defineProps<{
    scope: string;
    query: string;
    hits: SearchHit[];
    truncated: boolean;
    loading: boolean;
    error: string | null;
}>();

const emit = defineEmits<{
    open: [hit: SearchHit];
    close: [];
}>();

const nodeKind = (hit: SearchHit): ExplorerNodeKind => (hit.type === 'table' ? 'table' : hit.type === 'view' || hit.type === 'materialized_view' ? 'view' : hit.type);
</script>

<template>
    <section class="flex max-h-[45%] min-h-0 shrink-0 flex-col border-b border-line" aria-label="Object search results" data-testid="search-results">
        <div class="flex h-6 shrink-0 items-center gap-1.5 bg-surface-2 pr-1 pl-2 text-[11px] text-fg-muted">
            <span class="truncate">
                <template v-if="loading">Searching {{ scope }}…</template>
                <template v-else>{{ hits.length }}{{ truncated ? '+' : '' }} in {{ scope }}</template>
            </span>
            <button
                type="button"
                class="ml-auto grid size-5 shrink-0 place-items-center rounded hover:bg-hover hover:text-fg"
                aria-label="Close search results"
                @click="emit('close')"
            >
                <X class="size-3" />
            </button>
        </div>

        <div v-if="loading" class="flex items-center gap-2 px-3 py-2 text-[12px] text-fg-muted">
            <LoaderCircle class="size-3.5 animate-spin" /> Searching all objects…
        </div>
        <p v-else-if="error" class="flex items-start gap-1.5 px-3 py-2 text-[12px] text-danger" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0" /> {{ error }}
        </p>
        <p v-else-if="hits.length === 0" class="px-3 py-2 text-[12px] text-fg-subtle">No objects named like “{{ query }}”.</p>
        <ul v-else class="min-h-0 overflow-auto py-0.5" role="listbox" :aria-label="`Objects matching ${query}`">
            <li v-for="hit in hits" :key="`${hit.type}/${hit.schema}/${hit.table}/${hit.specificName ?? hit.name}`">
                <button
                    type="button"
                    role="option"
                    :aria-selected="false"
                    class="flex h-[22px] w-full items-center gap-1.5 px-2 text-left text-[12.5px] hover:bg-hover"
                    :title="`${TYPE_LABELS[hit.type]} ${hit.schema ? `${hit.schema}.` : ''}${hit.name}${hit.detail ? `\n${hit.detail}` : ''}`"
                    @click="emit('open', hit)"
                >
                    <ExplorerNodeIcon :node="{ id: '', label: hit.name, kind: nodeKind(hit), expandable: false }" />
                    <span class="truncate">{{ hit.name }}</span>
                    <span class="ml-1 truncate text-[11px] opacity-60">
                        {{ [hit.schema, hit.type === 'trigger' ? hit.table : null].filter(Boolean).join(' · ') || TYPE_LABELS[hit.type] }}
                    </span>
                </button>
            </li>
        </ul>
        <p v-if="!loading && truncated" class="shrink-0 px-3 py-1 text-[11px] text-fg-subtle">Showing the first results only; refine the search.</p>
    </section>
</template>
