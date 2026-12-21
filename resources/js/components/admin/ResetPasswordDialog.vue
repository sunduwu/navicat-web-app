<script setup lang="ts">
import { ref } from 'vue';
import { toApiError } from '@/services/http';
import type { AdminUser } from '@/types/admin';

/** A temporary password typed by the administrator; the user changes it at next sign-in. */
const props = defineProps<{ user: AdminUser; reset: (password: string, confirmation: string) => Promise<void> }>();
const emit = defineEmits<{ close: [] }>();

const password = ref('');
const confirmation = ref('');
const error = ref<string | null>(null);
const saving = ref(false);

async function submit(): Promise<void> {
    saving.value = true;
    error.value = null;

    try {
        await props.reset(password.value, confirmation.value);
        emit('close');
    } catch (caught) {
        const failure = toApiError(caught);
        error.value = Object.values(failure.fieldErrors).flat()[0] ?? failure.message;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="emit('close')" @mousedown.self="emit('close')">
        <form role="dialog" aria-modal="true" aria-labelledby="reset-title" class="w-full max-w-[400px] space-y-3 rounded-md border border-line-strong bg-surface-2 p-4 text-[12.5px] shadow-2xl" data-testid="reset-form" @submit.prevent="submit">
            <h2 id="reset-title" class="text-[13px] font-semibold">Reset the password of {{ user.name }}</h2>
            <p class="text-fg-muted">{{ user.name }} is signed out at once and must choose a new password at the next sign-in. Give them the temporary password yourself.</p>
            <input v-model="password" data-testid="reset-password" type="password" required autocomplete="new-password" placeholder="Temporary password" class="h-7 w-full rounded border border-line bg-surface px-2" />
            <input v-model="confirmation" data-testid="reset-password-confirmation" type="password" required autocomplete="new-password" placeholder="Confirm" class="h-7 w-full rounded border border-line bg-surface px-2" />
            <p v-if="error" class="text-danger" role="alert">{{ error }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="emit('close')">Cancel</button>
                <button type="submit" class="h-7 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-40" :disabled="saving">Reset password</button>
            </div>
        </form>
    </div>
</template>
