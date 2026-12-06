<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Database } from 'lucide-vue-next';

const page = usePage();
</script>

<template>
    <div class="flex h-full items-center justify-center overflow-auto bg-app p-4">
        <div class="w-full max-w-sm">
            <div class="mb-6 flex flex-col items-center gap-2 text-center">
                <span class="grid size-11 place-items-center rounded-lg bg-accent text-accent-fg shadow-sm">
                    <Database class="size-6" :stroke-width="1.75" />
                </span>
                <h1 class="text-lg font-semibold">{{ page.props.app.name }}</h1>
                <p class="text-[12.5px] text-fg-muted">Database management workspace</p>
            </div>
            <div class="rounded-lg border border-line bg-surface p-6 shadow-sm">
                <slot />
            </div>
        </div>
    </div>
</template>
