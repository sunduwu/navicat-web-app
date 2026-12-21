<script setup lang="ts">
import { LoaderCircle, Lock, ShieldCheck, TriangleAlert } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { adminApi } from '@/services/admin';
import { toApiError } from '@/services/http';
import { useMessagesStore } from '@/stores/messages';
import type { RoleMatrix } from '@/types/admin';
import type { WorkspaceTab } from '@/types/workspace';

/**
 * Phase 9A: which permissions each role has. Everyone with users.manage may read it; only
 * the Super Administrator saves. The Super Administrator always has everything.
 */
defineProps<{ tab: WorkspaceTab }>();

const messages = useMessagesStore();
const data = ref<RoleMatrix | null>(null);
/** The edited copy: role → permission values. */
const draft = ref<Record<string, string[]>>({});
const error = ref<string | null>(null);
const confirming = ref(false);
const saving = ref(false);

function copy(matrix: Record<string, string[]>): Record<string, string[]> {
    return Object.fromEntries(Object.entries(matrix).map(([role, permissions]) => [role, [...permissions]]));
}

async function load(): Promise<void> {
    error.value = null;
    try {
        data.value = await adminApi.roles();
        draft.value = copy(data.value.matrix);
    } catch (failure) {
        error.value = toApiError(failure).message;
    }
}

const has = (role: string, permission: string): boolean => draft.value[role]?.includes(permission) ?? false;

function toggle(role: string, permission: string, on: boolean): void {
    const current = draft.value[role] ?? [];
    const next = on ? [...current, permission] : current.filter((value) => value !== permission);
    // Keep the permission order of the grid.
    draft.value[role] = (data.value?.permissions ?? []).map((p) => p.value).filter((value) => next.includes(value));
}

const label = (permission: string): string => data.value?.permissions.find((p) => p.value === permission)?.label ?? permission;

/** Per changed role: what is added and removed. */
const changes = computed(() =>
    (data.value?.roles ?? [])
        .filter((role) => role.editable)
        .map((role) => {
            const before = data.value?.matrix[role.value] ?? [];
            const after = draft.value[role.value] ?? [];

            return {
                role,
                added: after.filter((p) => !before.includes(p)),
                removed: before.filter((p) => !after.includes(p)),
            };
        })
        .filter((change) => change.added.length > 0 || change.removed.length > 0),
);

async function save(): Promise<void> {
    saving.value = true;
    error.value = null;

    try {
        for (const change of changes.value) {
            const result = await adminApi.saveRole(change.role.value, draft.value[change.role.value] ?? []);
            if (data.value) data.value.matrix = result.matrix;
        }
        draft.value = copy(data.value?.matrix ?? {});
        confirming.value = false;
        messages.push('info', 'Role permissions saved. They apply from each user’s next request.');
    } catch (failure) {
        error.value = toApiError(failure).message;
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="roles-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <ShieldCheck class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="text-[13px] font-semibold">Roles &amp; Permissions</h1>
                <p class="truncate text-[11px] text-fg-muted">
                    Each user has one role. New users start as Read-Only. A shared connection can limit a user further, never extend a role.
                </p>
            </div>
            <button
                v-if="data?.canEdit"
                type="button"
                data-testid="save-roles"
                class="ml-auto h-7 shrink-0 rounded bg-accent px-3 text-[12px] font-medium text-accent-fg hover:opacity-90 disabled:opacity-40"
                :disabled="changes.length === 0 || saving"
                @click="confirming = true"
            >
                Save…
            </button>
            <span v-else-if="data" class="ml-auto flex shrink-0 items-center gap-1 text-[12px] text-fg-muted"><Lock class="size-3.5" /> Only a Super Administrator can change roles</span>
        </header>

        <p v-if="error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ error }}
        </p>

        <div class="min-h-0 flex-1 overflow-auto">
            <div v-if="!data" class="flex justify-center py-12"><LoaderCircle v-if="!error" class="size-4 animate-spin text-fg-muted" /></div>
            <table v-else class="border-collapse text-left text-[12.5px]">
                <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Permission</th>
                        <th v-for="role in data.roles" :key="role.value" class="border-b border-line px-3 py-1.5 text-center font-semibold">
                            {{ role.label }}
                            <Lock v-if="!role.editable" class="ml-0.5 inline size-3" aria-label="Always every permission" />
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="permission in data.permissions" :key="permission.value" class="hover:bg-surface-2">
                        <td class="border-b border-line px-3 py-1.5 whitespace-nowrap">{{ permission.label }}</td>
                        <td v-for="role in data.roles" :key="role.value" class="border-b border-line px-3 py-1.5 text-center" :data-cell="`${role.value}:${permission.value}`">
                            <input
                                type="checkbox"
                                class="size-3.5 accent-accent"
                                :aria-label="`${role.label}: ${permission.label}`"
                                :checked="has(role.value, permission.value)"
                                :disabled="!role.editable || !data.canEdit"
                                @change="toggle(role.value, permission.value, ($event.target as HTMLInputElement).checked)"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="confirming" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="confirming = false" @mousedown.self="confirming = false">
            <div role="alertdialog" aria-modal="true" aria-labelledby="roles-confirm-title" class="w-full max-w-[460px] rounded-md border border-line-strong bg-surface-2 p-4 text-[12.5px] shadow-2xl" data-testid="roles-confirm">
                <h2 id="roles-confirm-title" class="text-[13px] font-semibold">Change role permissions?</h2>
                <p class="mt-1 text-fg-muted">Every user with these roles gets the change on their next request.</p>
                <ul class="mt-2 space-y-1.5">
                    <li v-for="change in changes" :key="change.role.value">
                        <strong>{{ change.role.label }}</strong>
                        <ul class="ml-3">
                            <li v-for="p in change.added" :key="`a${p}`" class="text-success">+ {{ label(p) }}</li>
                            <li v-for="p in change.removed" :key="`r${p}`" class="text-danger">− {{ label(p) }}</li>
                        </ul>
                    </li>
                </ul>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="confirming = false">Cancel</button>
                    <button type="button" data-testid="confirm-save-roles" class="h-7 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-40" :disabled="saving" @click="save">
                        Save
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
