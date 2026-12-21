<script setup lang="ts">
import { Search, Trash2, TriangleAlert, Users } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { connectionsApi } from '@/services/connections';
import { toApiError } from '@/services/http';
import type { ConnectionProfile, ConnectionShare, ShareCandidate } from '@/types';

/**
 * The owner shares a saved connection with chosen users (Phase 9A). Shared users connect
 * with the stored credentials but never see them; what they may do is their role,
 * limited to reading for a read-only share.
 */
const props = defineProps<{ connection: ConnectionProfile }>();
const emit = defineEmits<{ close: [] }>();

const shares = ref<ConnectionShare[]>([]);
const candidates = ref<ShareCandidate[]>([]);
const query = ref('');
const error = ref<string | null>(null);

const shared = computed(() => new Set(shares.value.map((share) => share.userId)));
const sqlServer = computed(() => props.connection.type === 'sqlsrv');

async function load(): Promise<void> {
    try {
        shares.value = await connectionsApi.shares(props.connection.id);
    } catch (failure) {
        error.value = toApiError(failure).message;
    }
}

async function search(): Promise<void> {
    try {
        candidates.value = await connectionsApi.shareCandidates(props.connection.id, query.value.trim());
    } catch (failure) {
        error.value = toApiError(failure).message;
    }
}

async function act(call: () => Promise<unknown>): Promise<void> {
    error.value = null;
    try {
        await call();
    } catch (failure) {
        const caught = toApiError(failure);
        error.value = Object.values(caught.fieldErrors).flat()[0] ?? caught.message;
    }
    await load();
}

onMounted(() => void Promise.all([load(), search()]));
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="emit('close')" @mousedown.self="emit('close')">
        <div role="dialog" aria-modal="true" aria-labelledby="share-title" class="w-full max-w-[480px] space-y-3 rounded-md border border-line-strong bg-surface-2 p-4 text-[12.5px] shadow-2xl">
            <div class="flex items-center gap-2">
                <Users class="size-4 text-fg-muted" />
                <h2 id="share-title" class="text-[13px] font-semibold">Share {{ connection.name }}</h2>
            </div>
            <p class="text-fg-muted">
                People you share with connect with this connection's saved credentials but never see the password or other secrets, and cannot edit, copy or share it.
                Read-only allows browsing, running SQL read-only and exporting; read-write allows what their role allows.
            </p>
            <p v-if="sqlServer" class="flex gap-1.5 text-warning" role="note">
                <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                SQL Server has no read-only mode: a read-only share can browse and export tables but cannot run SQL.
            </p>
            <p v-if="error" class="text-danger" role="alert">{{ error }}</p>

            <section>
                <h3 class="mb-1 text-[11px] font-semibold tracking-wide text-fg-muted uppercase">Shared with</h3>
                <p v-if="shares.length === 0" class="text-fg-muted">Nobody yet.</p>
                <ul v-else class="space-y-1">
                    <li v-for="share in shares" :key="share.userId" class="flex items-center gap-2" :data-share="share.userId">
                        <span class="min-w-0 flex-1 truncate">
                            {{ share.name }} <span class="text-fg-muted">{{ share.email }}</span>
                            <span v-if="!share.active" class="text-[11px] text-fg-muted">(inactive)</span>
                        </span>
                        <select
                            :value="share.access"
                            class="h-6 rounded border border-line bg-surface px-1"
                            :aria-label="`Access of ${share.name}`"
                            @change="act(() => connectionsApi.share(connection.id, share.userId, ($event.target as HTMLSelectElement).value as 'read' | 'write'))"
                        >
                            <option value="read">Read-only</option>
                            <option value="write">Read-write</option>
                        </select>
                        <button type="button" data-action="unshare" class="grid size-6 place-items-center rounded border border-line hover:bg-hover" :aria-label="`Stop sharing with ${share.name}`" @click="act(() => connectionsApi.unshare(connection.id, share.userId))">
                            <Trash2 class="size-3.5" />
                        </button>
                    </li>
                </ul>
            </section>

            <section>
                <h3 class="mb-1 text-[11px] font-semibold tracking-wide text-fg-muted uppercase">Add people</h3>
                <label class="flex h-7 items-center gap-1 rounded border border-line bg-surface px-2">
                    <Search class="size-3.5 text-fg-subtle" />
                    <input v-model="query" data-testid="share-search" type="search" maxlength="100" placeholder="Name or email, then Enter" class="w-full bg-transparent outline-none" @keydown.enter.prevent="search" />
                </label>
                <ul class="mt-1 max-h-44 space-y-1 overflow-auto">
                    <li v-for="candidate in candidates.filter((c) => !shared.has(c.id))" :key="candidate.id" class="flex items-center gap-2" :data-candidate="candidate.id">
                        <span class="min-w-0 flex-1 truncate">{{ candidate.name }} <span class="text-fg-muted">{{ candidate.email }}</span></span>
                        <button type="button" data-action="add-read" class="h-6 rounded border border-line px-2 hover:bg-hover" @click="act(() => connectionsApi.share(connection.id, candidate.id, 'read'))">Read-only</button>
                        <button type="button" data-action="add-write" class="h-6 rounded border border-line px-2 hover:bg-hover" @click="act(() => connectionsApi.share(connection.id, candidate.id, 'write'))">Read-write</button>
                    </li>
                </ul>
            </section>

            <div class="flex justify-end">
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="emit('close')">Close</button>
            </div>
        </div>
    </div>
</template>
