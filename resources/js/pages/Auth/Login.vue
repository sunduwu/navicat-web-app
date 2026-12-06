<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';
import GuestLayout from '@/layouts/GuestLayout.vue';
import { routes } from '@/utils/routes';

defineProps<{
    status?: string | null;
}>();

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

function submit(): void {
    form.post(routes.loginStore(), {
        onFinish: () => form.reset('password'),
    });
}
</script>

<template>
    <GuestLayout>
        <Head title="Sign in" />

        <p v-if="status" class="mb-4 rounded border border-line bg-surface-2 px-3 py-2 text-[12.5px]" role="status">
            {{ status }}
        </p>

        <form class="space-y-4" novalidate @submit.prevent="submit">
            <div>
                <label for="email" class="mb-1 block text-[12px] font-medium text-fg-muted">E-mail</label>
                <input
                    id="email"
                    v-model="form.email"
                    type="email"
                    name="email"
                    autocomplete="username"
                    autofocus
                    required
                    class="h-8 w-full rounded border border-line bg-surface-2 px-2.5 focus:border-accent focus:outline-none"
                    :aria-invalid="form.errors.email !== undefined"
                    aria-describedby="email-error"
                />
                <p v-if="form.errors.email" id="email-error" class="mt-1 text-[12px] text-danger">{{ form.errors.email }}</p>
            </div>

            <div>
                <label for="password" class="mb-1 block text-[12px] font-medium text-fg-muted">Password</label>
                <input
                    id="password"
                    v-model="form.password"
                    type="password"
                    name="password"
                    autocomplete="current-password"
                    required
                    class="h-8 w-full rounded border border-line bg-surface-2 px-2.5 focus:border-accent focus:outline-none"
                    :aria-invalid="form.errors.password !== undefined"
                />
                <p v-if="form.errors.password" class="mt-1 text-[12px] text-danger">{{ form.errors.password }}</p>
            </div>

            <label class="flex items-center gap-2 text-[12.5px] text-fg-muted">
                <input v-model="form.remember" type="checkbox" name="remember" class="accent-accent" />
                Keep me signed in
            </label>

            <button
                type="submit"
                :disabled="form.processing"
                class="flex h-8 w-full items-center justify-center gap-2 rounded bg-accent font-medium text-accent-fg hover:opacity-90 disabled:opacity-60"
            >
                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                Sign in
            </button>
        </form>

        <p class="mt-5 text-center text-[11.5px] text-fg-subtle">
            Accounts are created by an administrator.
        </p>
    </GuestLayout>
</template>
