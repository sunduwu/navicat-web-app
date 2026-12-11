<script setup lang="ts">
import { Braces, CalendarClock, Database, Eye, Folder, FolderOpen, Hash, Layers, Server, SquareFunction, SquareTerminal, Table2, Zap } from 'lucide-vue-next';
import { computed, type Component } from 'vue';
import type { ExplorerNode } from '@/types/explorer';

const props = defineProps<{
    node: ExplorerNode;
    expanded?: boolean;
}>();

const icon = computed<Component>(() => {
    switch (props.node.kind) {
        case 'connection':
            return Server;
        case 'database':
            return Database;
        case 'schema':
            return Layers;
        case 'object-group':
            return props.expanded ? FolderOpen : Folder;
        case 'table':
            return Table2;
        case 'view':
            return Eye;
        case 'routine':
            return Braces;
        case 'procedure':
            return SquareTerminal;
        case 'function':
            return SquareFunction;
        case 'trigger':
            return Zap;
        case 'event':
            return CalendarClock;
        case 'sequence':
            return Hash;
        default:
            return Folder;
    }
});
</script>

<template>
    <component
        :is="icon"
        class="size-3.5 shrink-0"
        :class="node.kind === 'object-group' ? 'text-warning' : 'text-fg-muted'"
        :style="node.color ? { color: node.color } : undefined"
        :stroke-width="1.75"
    />
</template>
