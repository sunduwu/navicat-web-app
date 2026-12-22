<script setup lang="ts">
import { Copy } from 'lucide-vue-next';
import { computed, watch } from 'vue';
import { useMessagesStore } from '@/stores/messages';
import type { MonitorAction, ProcessData, ServerSession } from '@/types/monitor';
import { KILL_HINT, duration } from '@/utils/monitor';

/** The server's sessions, the selected one's query, and the two actions on it. */
const props = defineProps<{ data: ProcessData; search: string; hideIdle: boolean }>();
const emit = defineEmits<{ act: [action: MonitorAction, session: ServerSession] }>();
const selectedId = defineModel<string | null>('selected', { required: true });

const messages = useMessagesStore();

const shown = computed(() => {
    const needle = props.search.trim().toLowerCase();
    // An idle session that holds up another one is worth seeing.
    const blockers = new Set(props.data.sessions.flatMap((session) => session.blockedBy));

    return props.data.sessions.filter(
        (session) =>
            (!props.hideIdle || session.active || blockers.has(session.number)) &&
            (needle === '' ||
                [session.number, session.user, session.host, session.database, session.program, session.state, session.query].some((text) => text?.toLowerCase().includes(needle))),
    );
});
const selected = computed(() => shown.value.find((session) => session.id === selectedId.value) ?? null);

watch(
    () => props.data,
    (data) => {
        if (selectedId.value !== null && !data.sessions.some((session) => session.id === selectedId.value)) {
            selectedId.value = null;
        }
    },
);

/** Why the selected session cannot be stopped (or killed), or undefined. */
function unavailable(action: MonitorAction): string | undefined {
    const session = selected.value;

    if (!props.data.canKill) {
        return KILL_HINT;
    }
    if (action === 'stop' && props.data.stopUnavailable !== null) {
        return props.data.stopUnavailable;
    }
    if (session === null) {
        return 'Select a session first';
    }
    if (session.system || session.own) {
        return session.own ? 'This is the monitor’s own session' : 'This session belongs to the server';
    }

    return action === 'stop' && !session.active ? 'This session runs no query now' : undefined;
}

const line = (session: ServerSession): string => (session.own ? '(this monitor)' : (session.query ?? '').replace(/\s+/g, ' ').slice(0, 200));

async function copyQuery(): Promise<void> {
    try {
        await navigator.clipboard.writeText(selected.value?.query ?? '');
        messages.push('info', 'Copied the query.');
    } catch {
        messages.push('error', 'The browser did not allow copying to the clipboard.');
    }
}
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <p v-if="data.notice" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">{{ data.notice }}</p>
        <p v-if="data.truncated" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">Only the first {{ data.sessions.length.toLocaleString() }} sessions are shown.</p>

        <div class="min-h-0 flex-1 overflow-auto">
            <p v-if="shown.length === 0" class="px-6 py-10 text-center text-[12.5px] text-fg-muted">{{ data.sessions.length === 0 ? 'The server shows no sessions.' : 'No session matches.' }}</p>
            <table v-else class="w-full border-collapse text-left text-[12.5px]">
                <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th v-for="heading in ['Id', 'User', 'Host', 'Database', 'State']" :key="heading" class="border-b border-line px-3 py-1.5 font-semibold">{{ heading }}</th>
                        <th class="border-b border-line px-3 py-1.5 text-right font-semibold">Time</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold whitespace-nowrap">Blocked by</th>
                        <th class="w-full border-b border-line px-3 py-1.5 font-semibold">Query</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="session in shown"
                        :key="session.id"
                        class="cursor-default whitespace-nowrap"
                        :class="[session.id === selectedId ? 'bg-accent/15' : 'hover:bg-surface-2', session.active ? '' : 'text-fg-muted']"
                        :data-session="session.id"
                        :aria-selected="session.id === selectedId"
                        tabindex="0"
                        @click="selectedId = session.id"
                        @keydown.enter="selectedId = session.id"
                        @keydown.space.prevent="selectedId = session.id"
                    >
                        <td class="max-w-32 truncate border-b border-line px-3 py-1 tabular-nums" :title="session.number">{{ session.number }}</td>
                        <td class="max-w-40 truncate border-b border-line px-3 py-1">{{ session.user ?? '–' }}</td>
                        <td class="max-w-44 truncate border-b border-line px-3 py-1" :title="session.program ? `${session.host ?? '–'} · ${session.program}` : (session.host ?? undefined)">{{ session.host ?? '–' }}</td>
                        <td class="max-w-40 truncate border-b border-line px-3 py-1">{{ session.database ?? '–' }}</td>
                        <td class="max-w-48 truncate border-b border-line px-3 py-1" :title="session.state">{{ session.state }}</td>
                        <td class="border-b border-line px-3 py-1 text-right tabular-nums">{{ duration(session.seconds) }}</td>
                        <td class="border-b border-line px-3 py-1 tabular-nums" :class="session.blockedBy.length > 0 ? 'text-danger' : ''">{{ session.blockedBy.join(', ') }}</td>
                        <td class="max-w-0 truncate border-b border-line px-3 py-1 font-mono text-[12px]">{{ line(session) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <footer class="shrink-0 border-t border-line">
            <div v-if="selected" class="flex items-start gap-2 border-b border-line px-3 py-1.5">
                <pre class="max-h-32 min-w-0 flex-1 overflow-auto font-mono text-[12px] break-words whitespace-pre-wrap" data-testid="session-query">{{ selected.query ?? '(no query)' }}</pre>
                <button v-if="selected.query" type="button" class="flex h-6 shrink-0 items-center gap-1 rounded border border-line px-2 text-[12px] hover:bg-hover" data-action="copy" @click="copyQuery">
                    <Copy class="size-3.5" /> Copy
                </button>
            </div>
            <div class="flex justify-end gap-2 px-3 py-1.5 text-[12px]">
                <button
                    v-for="action in ['stop', 'kill'] as const"
                    :key="action"
                    type="button"
                    class="h-7 rounded border border-line px-2.5 hover:bg-hover disabled:opacity-40"
                    :class="action === 'kill' ? 'text-danger' : ''"
                    :disabled="unavailable(action) !== undefined"
                    :title="unavailable(action)"
                    :data-action="action"
                    @click="selected && emit('act', action, selected)"
                >
                    {{ action === 'stop' ? 'Stop Query…' : 'Kill Session…' }}
                </button>
            </div>
        </footer>
    </div>
</template>
