<script setup lang="ts">
import { LoaderCircle, Trash2 } from 'lucide-vue-next';
import { onMounted, ref } from 'vue';
import { adminApi } from '@/services/admin';
import { toApiError } from '@/services/http';
import type { AdminUser, UserConnection } from '@/types/admin';

/**
 * A user's connections as an administrator sees them (Phase 9A): no secrets, no way to
 * open them. Shares can be lowered, raised or revoked, and ownership transferred.
 */
const props = defineProps<{ owner: AdminUser; users: AdminUser[]; actorId: number }>();

const connections = ref<UserConnection[] | null>(null);
const error = ref<string | null>(null);
const transferTo = ref<Record<number, string>>({});

async function load(): Promise<void> {
    try {
        connections.value = await adminApi.userConnections(props.owner.id);
    } catch (failure) {
        error.value = toApiError(failure).message;
    }
}

async function act(call: () => Promise<void>): Promise<void> {
    error.value = null;
    try {
        await call();
    } catch (failure) {
        const caught = toApiError(failure);
        error.value = Object.values(caught.fieldErrors).flat()[0] ?? caught.message;
    }
    await load();
}

/** Active users other than the owner and the administrator (a transfer never goes to oneself). */
const targets = (): AdminUser[] => props.users.filter((user) => user.active && user.id !== props.owner.id && user.id !== props.actorId);

onMounted(load);
</script>

<template>
    <div class="border-b border-line bg-surface-2/60 px-6 py-2 text-[12px]" data-testid="user-connections">
        <p v-if="error" class="mb-1 text-danger" role="alert">{{ error }}</p>
        <LoaderCircle v-if="connections === null && !error" class="size-4 animate-spin text-fg-muted" />
        <p v-else-if="connections?.length === 0" class="text-fg-muted">{{ owner.name }} has no saved connections.</p>
        <ul v-else class="space-y-2">
            <li v-for="connection in connections" :key="connection.id" :data-connection="connection.id">
                <div class="flex flex-wrap items-center gap-2">
                    <strong>{{ connection.name }}</strong>
                    <span class="text-fg-muted">{{ connection.engine }}{{ connection.host ? ` · ${connection.host}` : '' }}</span>
                    <span class="ml-auto flex items-center gap-1">
                        <select v-model="transferTo[connection.id]" data-testid="transfer-to" class="h-6 rounded border border-line bg-surface px-1" aria-label="Transfer to">
                            <option value="">Transfer to…</option>
                            <option v-for="user in targets()" :key="user.id" :value="String(user.id)">{{ user.name }}</option>
                        </select>
                        <button
                            type="button"
                            data-action="transfer"
                            class="h-6 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                            :disabled="!transferTo[connection.id]"
                            @click="act(() => adminApi.transfer(owner.id, connection.id, Number(transferTo[connection.id])))"
                        >
                            Transfer
                        </button>
                    </span>
                </div>
                <p v-if="connection.shares.length === 0" class="ml-3 text-fg-muted">Not shared.</p>
                <ul v-else class="ml-3 space-y-0.5">
                    <li v-for="share in connection.shares" :key="share.userId" class="flex items-center gap-2">
                        <span>{{ share.name }}</span>
                        <select
                            :value="share.access"
                            data-testid="share-access"
                            class="h-6 rounded border border-line bg-surface px-1"
                            :aria-label="`Access of ${share.name}`"
                            :disabled="share.userId === actorId"
                            @change="act(() => adminApi.changeShare(owner.id, connection.id, share.userId, ($event.target as HTMLSelectElement).value as 'read' | 'write'))"
                        >
                            <option value="read">Read-only</option>
                            <option value="write">Read-write</option>
                        </select>
                        <button type="button" data-action="revoke-share" class="grid size-6 place-items-center rounded border border-line hover:bg-hover" :aria-label="`Remove the share of ${share.name}`" @click="act(() => adminApi.revokeShare(owner.id, connection.id, share.userId))">
                            <Trash2 class="size-3.5" />
                        </button>
                    </li>
                </ul>
            </li>
        </ul>
    </div>
</template>
