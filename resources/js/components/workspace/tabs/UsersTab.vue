<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Database, KeyRound, LoaderCircle, Pencil, RefreshCw, Search, TriangleAlert, UserPlus, Users } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import ResetPasswordDialog from '@/components/admin/ResetPasswordDialog.vue';
import UserConnectionsPanel from '@/components/admin/UserConnectionsPanel.vue';
import UserDialog from '@/components/admin/UserDialog.vue';
import { adminApi } from '@/services/admin';
import { toApiError } from '@/services/http';
import { useMessagesStore } from '@/stores/messages';
import type { AdminUser, RoleOption, SaveUserPayload } from '@/types/admin';
import type { WorkspaceTab } from '@/types/workspace';

/**
 * Phase 9A: account management. The server enforces every rule (no escalation, the last
 * Super Administrator stays); this tab mirrors them so impossible actions are not offered.
 */
defineProps<{ tab: WorkspaceTab }>();

const page = usePage();
const messages = useMessagesStore();
const actorId = computed<number>(() => Number(page.props.auth?.user?.id ?? 0));

const users = ref<AdminUser[]>([]);
const roles = ref<RoleOption[]>([]);
const search = ref('');
const loading = ref(false);
const error = ref<string | null>(null);
/** The dialog open now: a new user (null user), an edit, or a password reset. */
const editing = ref<{ user: AdminUser | null } | null>(null);
const resetting = ref<AdminUser | null>(null);
const deactivating = ref<AdminUser | null>(null);
const expanded = ref<number | null>(null);

async function load(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        [users.value, roles.value] = await Promise.all([adminApi.users(search.value.trim()), adminApi.assignableRoles()]);
    } catch (failure) {
        error.value = toApiError(failure).message;
    } finally {
        loading.value = false;
    }
}

async function saveUser(payload: SaveUserPayload): Promise<void> {
    const target = editing.value?.user ?? null;
    if (target) {
        await adminApi.updateUser(target.id, payload);
    } else {
        await adminApi.createUser(payload);
        messages.push('info', `${payload.name} can sign in now; they will be asked to choose their own password.`);
    }
    await load();
}

async function run(call: () => Promise<unknown>, done?: string): Promise<void> {
    error.value = null;
    try {
        await call();
        if (done) messages.push('info', done);
    } catch (failure) {
        const caught = toApiError(failure);
        error.value = Object.values(caught.fieldErrors).flat()[0] ?? caught.message;
    }
    await load();
}

async function confirmDeactivate(): Promise<void> {
    const target = deactivating.value;
    deactivating.value = null;
    if (target) await run(() => adminApi.deactivate(target.id), `${target.name} was deactivated.`);
}

const time = (value: string | null): string => (value === null ? 'Never' : new Date(value).toLocaleString());

onMounted(load);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="users-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <Users class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="text-[13px] font-semibold">Users</h1>
                <p class="truncate text-[11px] text-fg-muted">Accounts are never deleted: deactivate them to keep the audit trail.</p>
            </div>
            <label class="ml-auto flex h-7 items-center gap-1 rounded border border-line bg-surface px-2">
                <Search class="size-3.5 text-fg-subtle" />
                <input v-model="search" data-testid="user-search" type="search" placeholder="Name or email" maxlength="100" class="w-44 bg-transparent text-[12px] outline-none" @keydown.enter="load" />
            </label>
            <button type="button" class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-40" :disabled="loading" @click="load">
                <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" /> Refresh
            </button>
            <button type="button" data-testid="create-user" class="flex h-7 items-center gap-1.5 rounded bg-accent px-2.5 text-[12px] font-medium text-accent-fg hover:opacity-90" @click="editing = { user: null }">
                <UserPlus class="size-3.5" /> New User…
            </button>
        </header>

        <p v-if="error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ error }}
        </p>

        <div class="min-h-0 flex-1 overflow-auto">
            <div v-if="users.length === 0" class="flex justify-center py-12 text-[12.5px] text-fg-muted">
                <LoaderCircle v-if="loading" class="size-4 animate-spin" />
                <p v-else-if="!error">No users match.</p>
            </div>
            <table v-else class="w-full border-collapse text-left text-[12.5px]">
                <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Name</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Role</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Status</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Last sign-in</th>
                        <th class="border-b border-line px-3 py-1.5"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="user in users" :key="user.id">
                        <tr class="group hover:bg-surface-2" :data-user="user.id">
                            <td class="border-b border-line px-3 py-1.5">
                                <p class="font-medium">{{ user.name }} <span v-if="user.id === actorId" class="text-[11px] text-fg-muted">(you)</span></p>
                                <p class="text-[11px] text-fg-muted">{{ user.email }}</p>
                            </td>
                            <td class="border-b border-line px-3 py-1.5">{{ user.roleLabel }}</td>
                            <td class="border-b border-line px-3 py-1.5">
                                <span :class="user.active ? 'text-success' : 'text-fg-muted'">{{ user.active ? 'Active' : 'Inactive' }}</span>
                                <span v-if="user.mustChangePassword" class="ml-1 text-[11px] text-warning">must change password</span>
                            </td>
                            <td class="border-b border-line px-3 py-1.5 whitespace-nowrap text-fg-muted">{{ time(user.lastLoginAt) }}</td>
                            <td class="border-b border-line px-3 py-1">
                                <div class="flex justify-end gap-1 text-[12px]">
                                    <button type="button" data-action="connections" class="flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover" :aria-expanded="expanded === user.id" @click="expanded = expanded === user.id ? null : user.id">
                                        <Database class="size-3.5" /> Connections
                                    </button>
                                    <button type="button" data-action="edit" class="grid size-6 place-items-center rounded border border-line hover:bg-hover" :aria-label="`Edit ${user.name}`" @click="editing = { user }">
                                        <Pencil class="size-3.5" />
                                    </button>
                                    <button type="button" data-action="reset-password" class="grid size-6 place-items-center rounded border border-line hover:bg-hover" :aria-label="`Reset the password of ${user.name}`" @click="resetting = user">
                                        <KeyRound class="size-3.5" />
                                    </button>
                                    <button
                                        v-if="user.active"
                                        type="button"
                                        data-action="deactivate"
                                        class="h-6 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                                        :disabled="user.id === actorId"
                                        :title="user.id === actorId ? 'You cannot deactivate yourself.' : undefined"
                                        @click="deactivating = user"
                                    >
                                        Deactivate
                                    </button>
                                    <button v-else type="button" data-action="reactivate" class="h-6 rounded border border-line px-2 hover:bg-hover" @click="run(() => adminApi.reactivate(user.id), `${user.name} was reactivated.`)">
                                        Reactivate
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="expanded === user.id">
                            <td colspan="5" class="p-0">
                                <UserConnectionsPanel :owner="user" :users="users" :actor-id="actorId" />
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <UserDialog v-if="editing" :user="editing.user" :roles="roles" :self="editing.user?.id === actorId" :save="saveUser" @close="editing = null" />
        <ResetPasswordDialog v-if="resetting" :user="resetting" :reset="(password, confirmation) => run(() => adminApi.resetPassword(resetting!.id, password, confirmation), 'The password was reset.')" @close="resetting = null" />

        <div v-if="deactivating" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="deactivating = null" @mousedown.self="deactivating = null">
            <div role="alertdialog" aria-modal="true" aria-labelledby="deactivate-title" class="w-full max-w-[420px] rounded-md border border-line-strong bg-surface-2 p-4 text-[12.5px] shadow-2xl">
                <h2 id="deactivate-title" class="text-[13px] font-semibold">Deactivate {{ deactivating.name }}?</h2>
                <p class="mt-1 text-fg-muted">
                    They are signed out at once and cannot sign in until reactivated. Connections they shared keep working for the others; transfer them from “Connections”.
                </p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="deactivating = null">Cancel</button>
                    <button type="button" data-testid="confirm-deactivate" class="h-7 rounded bg-danger px-3 font-medium text-white hover:opacity-90" @click="confirmDeactivate">Deactivate</button>
                </div>
            </div>
        </div>
    </div>
</template>
