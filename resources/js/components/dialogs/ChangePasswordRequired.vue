<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { KeyRound } from 'lucide-vue-next';
import { routes } from '@/utils/routes';

/**
 * Phase 9A: a password typed by an administrator (new account or reset) must be replaced
 * before anything else. Covers the whole workspace; the API refuses everything else (409).
 */
defineProps<{ reset: boolean }>();

const form = useForm({ current_password: '', password: '', password_confirmation: '' });

function submit(): void {
    form.put(routes.settingsPassword(), {
        preserveScroll: true,
        onError: () => form.reset('current_password', 'password', 'password_confirmation'),
    });
}

const labels = { current_password: 'Current (temporary) password', password: 'New password', password_confirmation: 'Confirm new password' } as const;
</script>

<template>
    <div class="fixed inset-0 z-[60] grid place-items-center bg-surface p-4">
        <form role="dialog" aria-modal="true" aria-labelledby="must-change-title" class="w-full max-w-sm space-y-3 rounded-md border border-line-strong bg-surface-2 p-5 text-[12.5px] shadow-2xl" @submit.prevent="submit">
            <div class="flex items-center gap-2">
                <KeyRound class="size-4 text-fg-muted" />
                <h1 id="must-change-title" class="text-[14px] font-semibold">Choose your own password</h1>
            </div>
            <p v-if="reset" class="text-warning">An administrator reset your password.</p>
            <p class="text-fg-muted">The password you signed in with was set by an administrator. Choose a new one to continue.</p>
            <div v-for="field in (['current_password', 'password', 'password_confirmation'] as const)" :key="field">
                <label :for="`must-${field}`" class="mb-1 block text-[12px] text-fg-muted">{{ labels[field] }}</label>
                <input
                    :id="`must-${field}`"
                    v-model="form[field]"
                    type="password"
                    required
                    :autocomplete="field === 'current_password' ? 'current-password' : 'new-password'"
                    class="h-7 w-full rounded border border-line bg-surface px-2 focus:border-accent focus:outline-none"
                    :aria-invalid="form.errors[field] !== undefined"
                />
                <p v-if="form.errors[field]" class="mt-1 text-[12px] text-danger">{{ form.errors[field] }}</p>
            </div>
            <div class="flex items-center justify-between gap-2 pt-1">
                <button type="button" class="text-fg-muted hover:underline" @click="router.post(routes.logout())">Sign out</button>
                <button type="submit" :disabled="form.processing" class="rounded bg-accent px-3 py-1.5 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50">
                    {{ form.processing ? 'Saving…' : 'Change password' }}
                </button>
            </div>
        </form>
    </div>
</template>
