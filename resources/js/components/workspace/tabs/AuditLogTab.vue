<script setup lang="ts">
import { ChevronLeft, ChevronRight, LoaderCircle, RefreshCw, ScrollText, TriangleAlert, X } from 'lucide-vue-next';
import { onMounted, reactive, ref } from 'vue';
import { adminApi } from '@/services/admin';
import { toApiError } from '@/services/http';
import type { AuditEntry, AuditFilters } from '@/types/admin';
import type { WorkspaceTab } from '@/types/workspace';

/** Phase 9A: the audit log, read-only, newest first, filtered on the server. */
defineProps<{ tab: WorkspaceTab }>();

const filters = reactive({ action: '', from: '', to: '' });
/** Set by clicking a user or connection in a row; shown as removable chips. */
const byUser = ref<{ id: number; name: string } | null>(null);
const byConnection = ref<{ id: number; name: string } | null>(null);
/** The filters the shown page was loaded with (pages keep them). */
let applied: AuditFilters = {};
const entries = ref<AuditEntry[]>([]);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const loading = ref(false);
const error = ref<string | null>(null);

async function load(target: number): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        const result = await adminApi.audit({ page: target, ...applied });
        entries.value = result.data;
        page.value = target;
        lastPage.value = Math.max(1, result.meta.lastPage);
        total.value = result.meta.total;
    } catch (failure) {
        error.value = toApiError(failure).message;
    } finally {
        loading.value = false;
    }
}

function apply(): void {
    const next: AuditFilters = {};
    if (filters.action.trim() !== '') next.action = filters.action.trim();
    if (filters.from !== '') next.from = filters.from;
    if (filters.to !== '') next.to = filters.to;
    if (byUser.value) next.user = byUser.value.id;
    if (byConnection.value) next.connection = byConnection.value.id;
    applied = next;
    void load(1);
}

function filterUser(user: { id: number; name: string } | null): void {
    byUser.value = user;
    apply();
}

function filterConnection(connection: { id: number; name: string } | null): void {
    byConnection.value = connection;
    apply();
}

const connectionLabel = (entry: AuditEntry): string => (entry.connection ? (entry.connection.name ?? `#${entry.connection.id} (deleted)`) : '');

const time = (value: string): string => new Date(value).toLocaleString();

onMounted(() => void load(1));
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="audit-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <ScrollText class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="text-[13px] font-semibold">Audit Log</h1>
                <p class="truncate text-[11px] text-fg-muted">Sensitive operations, newest first. Entries cannot be changed; old ones are removed after the retention period.</p>
            </div>
            <button type="button" class="ml-auto flex h-7 shrink-0 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-40" :disabled="loading" @click="load(page)">
                <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" /> Refresh
            </button>
        </header>

        <form class="flex shrink-0 flex-wrap items-end gap-2 border-b border-line px-3 py-1.5 text-[12px]" data-testid="audit-filters" @submit.prevent="apply">
            <label class="flex flex-col gap-0.5">
                <span class="text-[11px] text-fg-muted">Action starts with</span>
                <input v-model="filters.action" data-testid="audit-action" type="text" maxlength="64" placeholder="e.g. connection." class="h-7 w-48 rounded border border-line bg-surface px-2" />
            </label>
            <label class="flex flex-col gap-0.5">
                <span class="text-[11px] text-fg-muted">From</span>
                <input v-model="filters.from" data-testid="audit-from" type="date" class="h-7 rounded border border-line bg-surface px-2" />
            </label>
            <label class="flex flex-col gap-0.5">
                <span class="text-[11px] text-fg-muted">To</span>
                <input v-model="filters.to" data-testid="audit-to" type="date" class="h-7 rounded border border-line bg-surface px-2" />
            </label>
            <button type="submit" class="h-7 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90">Apply</button>
            <span v-if="byUser" data-testid="audit-chip-user" class="flex h-7 items-center gap-1 rounded-full border border-line bg-surface-2 pl-2.5 pr-1">
                User: {{ byUser.name }}
                <button type="button" class="grid size-5 place-items-center rounded-full hover:bg-hover" aria-label="Clear the user filter" @click="filterUser(null)"><X class="size-3" /></button>
            </span>
            <span v-if="byConnection" data-testid="audit-chip-connection" class="flex h-7 items-center gap-1 rounded-full border border-line bg-surface-2 pl-2.5 pr-1">
                Connection: {{ byConnection.name }}
                <button type="button" class="grid size-5 place-items-center rounded-full hover:bg-hover" aria-label="Clear the connection filter" @click="filterConnection(null)"><X class="size-3" /></button>
            </span>
            <span class="ml-auto self-center text-fg-muted tabular-nums">{{ total.toLocaleString() }} entries</span>
        </form>

        <p v-if="error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ error }}
        </p>

        <div class="min-h-0 flex-1 overflow-auto">
            <div v-if="entries.length === 0" class="flex justify-center px-6 py-12 text-[12.5px] text-fg-muted">
                <LoaderCircle v-if="loading" class="size-4 animate-spin" />
                <p v-else-if="!error">No entries match.</p>
            </div>
            <table v-else class="w-full border-collapse text-left text-[12.5px]">
                <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Time</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">User</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Action</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Connection</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">IP</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Details</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="entry in entries" :key="entry.id" class="align-top hover:bg-surface-2" :data-entry="entry.id">
                        <td class="border-b border-line px-3 py-1.5 whitespace-nowrap text-fg-muted">{{ time(entry.occurredAt) }}</td>
                        <td class="border-b border-line px-3 py-1.5">
                            <button v-if="entry.user" type="button" data-filter="user" class="hover:underline" :title="`Only entries of ${entry.user.name}`" @click="filterUser(entry.user)">{{ entry.user.name }}</button>
                            <span v-else>—</span>
                        </td>
                        <td class="border-b border-line px-3 py-1.5 font-mono text-[12px]">{{ entry.action }}</td>
                        <td class="border-b border-line px-3 py-1.5">
                            <button
                                v-if="entry.connection"
                                type="button"
                                data-filter="connection"
                                class="hover:underline"
                                :title="`Only entries of ${connectionLabel(entry)}`"
                                @click="filterConnection({ id: entry.connection.id, name: connectionLabel(entry) })"
                            >
                                {{ connectionLabel(entry) }}
                            </button>
                        </td>
                        <td class="border-b border-line px-3 py-1.5 font-mono text-[12px] text-fg-muted">{{ entry.ip ?? '' }}</td>
                        <td class="border-b border-line px-3 py-1.5">
                            <ul class="space-y-0.5 text-[12px] text-fg-muted">
                                <li v-if="entry.subject">{{ entry.subject.type }}: #{{ entry.subject.id }}</li>
                                <li v-for="(value, key) in entry.context" :key="key" class="break-all">{{ key }}: {{ value === null ? 'null' : String(value) }}</li>
                            </ul>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <footer class="flex shrink-0 items-center justify-end gap-2 border-t border-line px-3 py-1 text-[12px]">
            <span class="text-fg-muted tabular-nums">Page {{ page }} of {{ lastPage }}</span>
            <button type="button" class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40" aria-label="Previous page" :disabled="loading || page <= 1" @click="load(page - 1)">
                <ChevronLeft class="size-3.5" />
            </button>
            <button type="button" data-testid="audit-next" class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40" aria-label="Next page" :disabled="loading || page >= lastPage" @click="load(page + 1)">
                <ChevronRight class="size-3.5" />
            </button>
        </footer>
    </div>
</template>
