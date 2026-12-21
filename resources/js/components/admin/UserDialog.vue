<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { toApiError } from '@/services/http';
import type { AdminUser, RoleOption, SaveUserPayload } from '@/types/admin';

/**
 * Create (with an initial password the user must change) or edit a user (Phase 9A).
 * The role list is what the server lets this administrator give.
 */
const props = defineProps<{ user: AdminUser | null; roles: RoleOption[]; self: boolean; save: (payload: SaveUserPayload) => Promise<void> }>();
const emit = defineEmits<{ close: [] }>();

const creating = computed(() => props.user === null);
const form = reactive({
    name: props.user?.name ?? '',
    email: props.user?.email ?? '',
    role: props.user?.role ?? 'read_only',
    password: '',
    passwordConfirmation: '',
});
const errors = ref<Record<string, string[]>>({});
const failure = ref<string | null>(null);
const saving = ref(false);
const first = ref<HTMLInputElement | null>(null);

/** The user's current role stays choosable even when this administrator could not give it. */
const roleOptions = computed<RoleOption[]>(() =>
    props.user && !props.roles.some((role) => role.value === props.user!.role) ? [{ value: props.user.role, label: props.user.roleLabel }, ...props.roles] : props.roles,
);

async function submit(): Promise<void> {
    saving.value = true;
    errors.value = {};
    failure.value = null;

    try {
        await props.save({
            name: form.name.trim(),
            email: form.email.trim(),
            role: form.role,
            ...(creating.value ? { password: form.password, password_confirmation: form.passwordConfirmation } : {}),
        });
        emit('close');
    } catch (caught) {
        const error = toApiError(caught);
        errors.value = error.fieldErrors;
        failure.value = Object.keys(error.fieldErrors).length > 0 ? null : error.message;
    } finally {
        saving.value = false;
    }
}

onMounted(async () => {
    await nextTick();
    first.value?.focus();
});
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="emit('close')" @mousedown.self="emit('close')">
        <form
            role="dialog"
            aria-modal="true"
            aria-labelledby="user-dialog-title"
            class="w-full max-w-[420px] space-y-3 rounded-md border border-line-strong bg-surface-2 p-4 text-[12.5px] shadow-2xl"
            data-testid="user-form"
            @submit.prevent="submit"
        >
            <h2 id="user-dialog-title" class="text-[13px] font-semibold">{{ creating ? 'New user' : `Edit ${user?.name}` }}</h2>

            <label class="block space-y-0.5">
                <span class="text-[11.5px] text-fg-muted">Name</span>
                <input ref="first" v-model="form.name" data-testid="user-name" type="text" required maxlength="255" class="h-7 w-full rounded border border-line bg-surface px-2" />
                <span v-for="message in errors.name ?? []" :key="message" class="block text-danger">{{ message }}</span>
            </label>
            <label class="block space-y-0.5">
                <span class="text-[11.5px] text-fg-muted">Email</span>
                <input v-model="form.email" data-testid="user-email" type="email" required maxlength="255" autocomplete="off" class="h-7 w-full rounded border border-line bg-surface px-2" />
                <span v-for="message in errors.email ?? []" :key="message" class="block text-danger">{{ message }}</span>
            </label>
            <label class="block space-y-0.5">
                <span class="text-[11.5px] text-fg-muted">Role</span>
                <select v-model="form.role" data-testid="user-role" class="h-7 w-full rounded border border-line bg-surface px-1.5" :disabled="self" :title="self ? 'You cannot change your own role.' : undefined">
                    <option v-for="role in roleOptions" :key="role.value" :value="role.value">{{ role.label }}</option>
                </select>
                <span v-for="message in [...(errors.role ?? []), ...(errors.user ?? [])]" :key="message" class="block text-danger">{{ message }}</span>
            </label>

            <template v-if="creating">
                <label class="block space-y-0.5">
                    <span class="text-[11.5px] text-fg-muted">Initial password (the user must change it at first sign-in)</span>
                    <input v-model="form.password" data-testid="user-password" type="password" required autocomplete="new-password" class="h-7 w-full rounded border border-line bg-surface px-2" />
                    <span v-for="message in errors.password ?? []" :key="message" class="block text-danger">{{ message }}</span>
                </label>
                <label class="block space-y-0.5">
                    <span class="text-[11.5px] text-fg-muted">Confirm password</span>
                    <input v-model="form.passwordConfirmation" data-testid="user-password-confirmation" type="password" required autocomplete="new-password" class="h-7 w-full rounded border border-line bg-surface px-2" />
                </label>
            </template>

            <p v-if="failure" class="text-danger" role="alert">{{ failure }}</p>

            <div class="flex justify-end gap-2 pt-1">
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="emit('close')">Cancel</button>
                <button type="submit" class="h-7 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-40" :disabled="saving">
                    {{ creating ? 'Create' : 'Save' }}
                </button>
            </div>
        </form>
    </div>
</template>
