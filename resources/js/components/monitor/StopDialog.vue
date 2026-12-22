<script setup lang="ts">
import { TriangleAlert } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import type { MonitorAction, ServerSession } from '@/types/monitor';

/** Asks before a query is stopped or a session killed. It names the session as it was when asked. */
const props = defineProps<{ action: MonitorAction; session: ServerSession; busy: boolean }>();
const emit = defineEmits<{ confirm: []; cancel: [] }>();

const cancelButton = ref<HTMLButtonElement | null>(null);
const text = computed(() =>
    props.action === 'stop'
        ? { title: 'Stop this query?', effect: 'The query is interrupted. The session stays open.', confirm: 'Stop Query' }
        : { title: 'Kill this session?', effect: 'The session is closed and its open transaction is rolled back. Its program may show an error.', confirm: 'Kill Session' },
);

onMounted(() => cancelButton.value?.focus());
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="emit('cancel')" @mousedown.self="emit('cancel')">
        <div
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="monitor-dialog-title"
            aria-describedby="monitor-dialog-text"
            class="w-full max-w-[520px] rounded-md border border-line-strong bg-surface-2 p-4 shadow-2xl"
        >
            <div class="flex gap-3">
                <TriangleAlert class="size-5 shrink-0 text-danger" />
                <div class="min-w-0 flex-1 space-y-1.5 text-[12.5px]">
                    <h2 id="monitor-dialog-title" class="text-[13px] font-semibold">{{ text.title }}</h2>
                    <p id="monitor-dialog-text" class="text-fg-muted">{{ text.effect }}</p>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
                        <dt class="text-fg-muted">Session</dt>
                        <dd class="break-all">{{ session.number }}</dd>
                        <dt class="text-fg-muted">User</dt>
                        <dd class="break-all">{{ session.user ?? '–' }}</dd>
                        <dt class="text-fg-muted">Host</dt>
                        <dd class="break-all">{{ session.host ?? '–' }}</dd>
                    </dl>
                    <pre class="max-h-40 overflow-auto rounded border border-line bg-surface p-2 font-mono text-[12px] break-words whitespace-pre-wrap">{{ session.query ?? '(no query)' }}</pre>
                </div>
            </div>
            <div class="mt-4 flex justify-end gap-2 text-[12.5px]">
                <button ref="cancelButton" type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover disabled:opacity-40" :disabled="busy" @click="emit('cancel')">Cancel</button>
                <button type="button" class="h-7 rounded bg-danger px-3 font-medium text-white hover:opacity-90 disabled:opacity-40" :disabled="busy" data-action="confirm" @click="emit('confirm')">
                    {{ text.confirm }}
                </button>
            </div>
        </div>
    </div>
</template>
