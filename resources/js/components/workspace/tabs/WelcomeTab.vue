<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { CircleCheck, Circle, ShieldCheck } from 'lucide-vue-next';
import { computed } from 'vue';
import { useAppCommands, type AppCommand } from '@/composables/useAppCommands';

const page = usePage();
const { commands } = useAppCommands();

const user = computed(() => page.props.auth.user);
const permissions = computed(() => page.props.auth.permissions);

const quickActions: AppCommand[] = [
    commands.newConnection,
    commands.newQuery,
    commands.openEngines,
    commands.openShortcuts,
    commands.openSettings,
];

const roadmap = [
    { phase: 1, title: 'Foundation', detail: 'Auth, roles, layout, explorer shell, tabs, themes', done: true },
    { phase: 2, title: 'Database connectivity', detail: 'Drivers (MySQL, MariaDB, PostgreSQL, SQLite), connection profiles', done: true },
    { phase: 3, title: 'Database explorer', detail: 'Schema, table, column, index and FK browsing', done: true },
    { phase: 4, title: 'SQL workspace', detail: 'Monaco editor, execution, results, history', done: true },
    { phase: 5, title: 'Data management', detail: 'Data grid, inline editing, filters, pagination', done: true },
    { phase: 6, title: 'Schema management', detail: 'Tables, views, routines and triggers', done: true },
    { phase: 7, title: 'Import & export', detail: 'CSV, JSON, SQL, XLSX, XML', done: true },
    { phase: 8, title: 'Advanced engines', detail: '8A done: SQL Server, SSL certificates. Next: CockroachDB, SSH (8B), Oracle (8C)', done: false },
    { phase: 9, title: 'Administration', detail: 'Backup/restore, permissions, audit logs, monitoring', done: false },
];
</script>

<template>
    <div class="mx-auto max-w-4xl px-8 py-8">
        <h1 class="text-xl font-semibold">Welcome back, {{ user?.name }}</h1>
        <p class="mt-1 text-fg-muted">
            Signed in as <span class="font-medium text-fg">{{ user?.roleLabel }}</span>.
        </p>

        <div class="mt-6 grid gap-6 md:grid-cols-2">
            <section class="rounded-md border border-line">
                <h2 class="border-b border-line bg-surface-2 px-3 py-2 text-[12px] font-semibold">Start</h2>
                <ul class="p-1">
                    <li v-for="command in quickActions" :key="command.id">
                        <button
                            type="button"
                            :disabled="command.unavailable !== undefined"
                            class="flex w-full items-center gap-2.5 rounded px-2 py-1.5 text-left enabled:hover:bg-hover disabled:cursor-not-allowed disabled:opacity-50"
                            :title="command.unavailable"
                            @click="command.run?.()"
                        >
                            <component :is="command.icon" class="size-4 text-accent" :stroke-width="1.75" />
                            <span class="flex-1">{{ command.label }}</span>
                            <span v-if="command.unavailable" class="text-[11px] text-fg-subtle">
                                {{ command.unavailable.replace('Available in ', '') }}
                            </span>
                            <kbd v-else-if="command.shortcut" class="font-sans text-[11px] text-fg-subtle">{{ command.shortcut }}</kbd>
                        </button>
                    </li>
                </ul>
            </section>

            <section class="rounded-md border border-line">
                <h2 class="flex items-center gap-1.5 border-b border-line bg-surface-2 px-3 py-2 text-[12px] font-semibold">
                    <ShieldCheck class="size-3.5" />
                    Your permissions
                </h2>
                <ul class="flex flex-wrap gap-1.5 p-3" data-testid="permissions">
                    <li
                        v-for="permission in permissions"
                        :key="permission"
                        class="rounded border border-line bg-surface-2 px-1.5 py-0.5 font-mono text-[11px]"
                    >
                        {{ permission }}
                    </li>
                    <li v-if="permissions.length === 0" class="text-fg-subtle">No permissions assigned.</li>
                </ul>
            </section>
        </div>

        <section class="mt-6 rounded-md border border-line">
            <h2 class="border-b border-line bg-surface-2 px-3 py-2 text-[12px] font-semibold">Roadmap</h2>
            <ol class="divide-y divide-line">
                <li v-for="step in roadmap" :key="step.phase" class="flex items-center gap-3 px-3 py-1.5">
                    <CircleCheck v-if="step.done" class="size-4 shrink-0 text-success" />
                    <Circle v-else class="size-4 shrink-0 text-fg-subtle" />
                    <span class="w-16 shrink-0 text-[11.5px] text-fg-subtle">Phase {{ step.phase }}</span>
                    <span class="w-48 shrink-0 font-medium">{{ step.title }}</span>
                    <span class="truncate text-fg-muted">{{ step.detail }}</span>
                </li>
            </ol>
        </section>
    </div>
</template>
