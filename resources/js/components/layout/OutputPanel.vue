<script setup lang="ts">
import { CircleAlert, CircleCheck, Info, Trash2, TriangleAlert, X } from 'lucide-vue-next';
import { nextTick, onMounted, ref, watch } from 'vue';
import { useLayoutStore } from '@/stores/layout';
import { type MessageLevel, useMessagesStore } from '@/stores/messages';

const messages = useMessagesStore();
const layout = useLayoutStore();
const list = ref<HTMLElement | null>(null);

const icons = { info: Info, success: CircleCheck, warning: TriangleAlert, error: CircleAlert } as const;
const colors: Record<MessageLevel, string> = {
    info: 'text-accent',
    success: 'text-success',
    warning: 'text-warning',
    error: 'text-danger',
};

function time(date: Date): string {
    return date.toLocaleTimeString(undefined, { hour12: false });
}

async function scrollToEnd(): Promise<void> {
    await nextTick();
    list.value?.scrollTo({ top: list.value.scrollHeight });
}

onMounted(() => {
    messages.markRead();
    void scrollToEnd();
});

watch(
    () => messages.items.length,
    () => {
        messages.markRead();
        void scrollToEnd();
    },
);
</script>

<template>
    <section class="flex h-full min-h-0 flex-col bg-surface" aria-label="Messages">
        <div class="flex h-7 shrink-0 items-center gap-2 border-b border-line bg-surface-2 px-2 text-[12px]">
            <span class="border-b-2 border-accent py-1 font-medium">Messages</span>
            <div class="ml-auto flex items-center gap-0.5">
                <button
                    type="button"
                    class="grid size-5 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    title="Clear messages"
                    aria-label="Clear messages"
                    @click="messages.clear()"
                >
                    <Trash2 class="size-3.5" />
                </button>
                <button
                    type="button"
                    class="grid size-5 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    title="Close panel (Ctrl+J)"
                    aria-label="Close messages panel"
                    @click="layout.toggleOutput()"
                >
                    <X class="size-3.5" />
                </button>
            </div>
        </div>
        <ol ref="list" class="min-h-0 flex-1 overflow-auto py-1 font-mono text-[12px]">
            <li v-if="messages.items.length === 0" class="px-3 py-2 font-sans text-fg-subtle">No messages.</li>
            <li v-for="message in messages.items" :key="message.id" class="flex items-start gap-2 px-3 py-0.5 hover:bg-surface-2">
                <span class="shrink-0 text-fg-subtle">[{{ time(message.at) }}]</span>
                <component :is="icons[message.level]" class="mt-0.5 size-3.5 shrink-0" :class="colors[message.level]" />
                <span class="break-all whitespace-pre-wrap">{{ message.text }}</span>
            </li>
        </ol>
    </section>
</template>
