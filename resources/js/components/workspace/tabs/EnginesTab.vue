<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { DatabaseEngine } from '@/types';
import { engineStatus } from '@/utils/engines';

const page = usePage<{ engines?: DatabaseEngine[] }>();
const engines = computed(() => page.props.engines ?? []);
</script>

<template>
    <div class="px-6 py-6">
        <h1 class="text-lg font-semibold">Database Engines</h1>
        <p class="mt-1 max-w-3xl text-fg-muted">
            Status is reported by the server: an engine becomes usable once its driver is registered and the
            required PHP extension is loaded on the server.
        </p>

        <div class="mt-5 overflow-x-auto rounded-md border border-line">
            <table class="w-full border-collapse text-left text-[12.5px]">
                <thead class="bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Engine</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Status</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Default port</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">PHP extension</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Schemas</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Explorer objects</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="engine in engines" :key="engine.type" class="hover:bg-surface-2" :data-engine="engine.type">
                        <td class="border-b border-line px-3 py-1.5 font-medium">{{ engine.label }}</td>
                        <td class="border-b border-line px-3 py-1.5">
                            <span class="inline-flex items-center gap-1.5" :title="engineStatus(engine).description">
                                <span class="size-2 rounded-full" :class="engineStatus(engine).dotClass" />
                                {{ engine.available ? 'Ready' : engine.driverRegistered ? 'Extension missing' : `Planned · Phase ${engine.plannedPhase}` }}
                            </span>
                        </td>
                        <td class="border-b border-line px-3 py-1.5 font-mono text-[12px]">{{ engine.defaultPort ?? 'file' }}</td>
                        <td class="border-b border-line px-3 py-1.5">
                            <span class="font-mono text-[12px]">{{ engine.requiredExtension }}</span>
                            <span class="ml-1.5 text-[11px]" :class="engine.extensionLoaded ? 'text-success' : 'text-fg-subtle'">
                                {{ engine.extensionLoaded ? 'loaded' : 'not loaded' }}
                            </span>
                        </td>
                        <td class="border-b border-line px-3 py-1.5">{{ engine.supportsSchemas ? 'Yes' : 'No' }}</td>
                        <td class="border-b border-line px-3 py-1.5 text-fg-muted">
                            {{ engine.objectTypes.map((object) => object.label).join(', ') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
