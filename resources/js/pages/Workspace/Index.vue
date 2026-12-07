<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ExplorerPanel from '@/components/explorer/ExplorerPanel.vue';
import WorkspaceArea from '@/components/workspace/WorkspaceArea.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import type { ConnectionProfile, DatabaseEngine } from '@/types';

defineProps<{
    engines: DatabaseEngine[];
    connections: ConnectionProfile[];
}>();
</script>

<template>
    <AppLayout>
        <Head title="Workspace" />

        <template #explorer>
            <ExplorerPanel :connections="connections" :engines="engines" />
        </template>

        <WorkspaceArea />
    </AppLayout>
</template>
