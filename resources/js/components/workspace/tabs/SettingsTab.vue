<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Monitor, Moon, Sun } from 'lucide-vue-next';
import { type ThemePreference, useTheme } from '@/composables/useTheme';
import { useMessagesStore } from '@/stores/messages';
import { routes } from '@/utils/routes';

const theme = useTheme();
const messages = useMessagesStore();

const themeOptions: { value: ThemePreference; label: string; icon: typeof Sun }[] = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'System', icon: Monitor },
];

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

function updatePassword(): void {
    form.put(routes.settingsPassword(), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            form.reset();
            messages.push('success', 'Password updated. Other sessions have been signed out.');
        },
        onError: () => form.reset('current_password', 'password', 'password_confirmation'),
    });
}
</script>

<template>
    <div class="max-w-2xl px-6 py-6">
        <h1 class="text-lg font-semibold">Settings</h1>

        <section class="mt-5">
            <h2 class="mb-2 text-[11px] font-semibold tracking-wide text-fg-muted uppercase">Appearance</h2>
            <div class="flex gap-2" role="radiogroup" aria-label="Theme">
                <button
                    v-for="option in themeOptions"
                    :key="option.value"
                    type="button"
                    role="radio"
                    :aria-checked="theme.preference.value === option.value"
                    class="flex w-28 flex-col items-center gap-1.5 rounded-md border px-3 py-3"
                    :class="
                        theme.preference.value === option.value
                            ? 'border-accent bg-accent-soft'
                            : 'border-line hover:bg-hover'
                    "
                    @click="theme.setPreference(option.value)"
                >
                    <component :is="option.icon" class="size-5" :stroke-width="1.5" />
                    {{ option.label }}
                </button>
            </div>
        </section>

        <section class="mt-8">
            <h2 class="mb-2 text-[11px] font-semibold tracking-wide text-fg-muted uppercase">Change password</h2>
            <form class="max-w-sm space-y-3" @submit.prevent="updatePassword">
                <div v-for="field in (['current_password', 'password', 'password_confirmation'] as const)" :key="field">
                    <label :for="`settings-${field}`" class="mb-1 block text-[12px] text-fg-muted">
                        {{ { current_password: 'Current password', password: 'New password', password_confirmation: 'Confirm new password' }[field] }}
                    </label>
                    <input
                        :id="`settings-${field}`"
                        v-model="form[field]"
                        type="password"
                        :autocomplete="field === 'current_password' ? 'current-password' : 'new-password'"
                        required
                        class="h-7 w-full rounded border border-line bg-surface-2 px-2 focus:border-accent focus:outline-none"
                        :aria-invalid="form.errors[field] !== undefined"
                    />
                    <p v-if="form.errors[field]" class="mt-1 text-[12px] text-danger">{{ form.errors[field] }}</p>
                </div>
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="rounded bg-accent px-3 py-1.5 text-[12.5px] font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                >
                    {{ form.processing ? 'Saving…' : 'Update password' }}
                </button>
            </form>
        </section>
    </div>
</template>
