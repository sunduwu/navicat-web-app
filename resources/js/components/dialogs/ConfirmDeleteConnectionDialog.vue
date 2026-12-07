<script setup lang="ts">
import { TriangleAlert } from 'lucide-vue-next';
import { nextTick, ref, watch } from 'vue';
import { useConnectionsStore } from '@/stores/connections';

const store = useConnectionsStore();
const cancelButton = ref<HTMLButtonElement | null>(null);

watch(
    () => store.pendingDelete,
    async (profile) => {
        if (profile) {
            await nextTick();
            cancelButton.value?.focus();
        }
    },
);

async function confirm(): Promise<void> {
    const profile = store.pendingDelete;
    store.pendingDelete = null;

    if (profile) {
        await store.remove(profile.id);
    }
}
</script>

<template>
    <div
        v-if="store.pendingDelete"
        class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4"
        @keydown.escape="store.pendingDelete = null"
        @mousedown.self="store.pendingDelete = null"
    >
        <div
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="delete-connection-title"
            aria-describedby="delete-connection-text"
            class="w-full max-w-[420px] rounded-md border border-line-strong bg-surface-2 p-4 shadow-2xl"
        >
            <div class="flex gap-3">
                <TriangleAlert class="size-5 shrink-0 text-danger" />
                <div class="space-y-1.5 text-[12.5px]">
                    <h2 id="delete-connection-title" class="text-[13px] font-semibold">Delete connection?</h2>
                    <p id="delete-connection-text" class="text-fg-muted">
                        The saved connection <strong class="text-fg">{{ store.pendingDelete.name }}</strong> and its stored
                        credentials will be removed. The database itself is not affected.
                    </p>
                </div>
            </div>
            <div class="mt-4 flex justify-end gap-2 text-[12.5px]">
                <button ref="cancelButton" type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" @click="store.pendingDelete = null">
                    Cancel
                </button>
                <button type="button" class="h-7 rounded bg-danger px-3 font-medium text-white hover:opacity-90" @click="confirm">
                    Delete
                </button>
            </div>
        </div>
    </div>
</template>
