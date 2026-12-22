<script setup lang="ts">
import { Activity, LoaderCircle, Pause, Play, Plug, RefreshCw, TriangleAlert } from 'lucide-vue-next';
import { computed, reactive, ref, shallowRef, watch } from 'vue';
import JobList from '@/components/monitor/JobList.vue';
import ProcessList from '@/components/monitor/ProcessList.vue';
import StopDialog from '@/components/monitor/StopDialog.vue';
import ValueList from '@/components/monitor/ValueList.vue';
import { useMonitorPolling } from '@/composables/useMonitorPolling';
import { toApiError } from '@/services/http';
import { monitorApi } from '@/services/monitor';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { JobData, MonitorAction, MonitorSection, ProcessData, ServerSession, StatusData, VariableData } from '@/types/monitor';
import type { WorkspaceTab } from '@/types/workspace';
import { duration, rate } from '@/utils/monitor';

/** What runs on one connection's server now (Phase 9C). Only the section on screen is read. */
const props = defineProps<{ tab: WorkspaceTab }>();

const SECTIONS: { id: MonitorSection; label: string }[] = [
    { id: 'processes', label: 'Processes' },
    { id: 'status', label: 'Status' },
    { id: 'variables', label: 'Variables' },
    { id: 'jobs', label: 'Background jobs' },
];
const PAUSED = {
    user: 'Paused.',
    idle: 'Paused: no activity for 10 minutes.',
    error: 'Not refreshing: what you see may be old. Choose Refresh to try again.',
};

const connections = useConnectionsStore();
const messages = useMessagesStore();
const workspace = useWorkspaceStore();

const connectionId = Number(props.tab.params.connectionId);
const profile = computed(() => connections.byId(connectionId));
/** The server said the connection is closed, before the explorer knows. */
const lost = ref(false);
const connected = computed(() => profile.value?.state.status === 'connected' && !lost.value);
const active = computed(() => workspace.activeId === props.tab.id && connected.value);

const section = ref<MonitorSection>('processes');
const search = reactive<Record<MonitorSection, string>>({ processes: '', status: '', variables: '', jobs: '' });
const hideIdle = ref(false);
const selected = ref<string | null>(null);

const processes = shallowRef<ProcessData | null>(null);
const status = shallowRef<StatusData | null>(null);
const variables = shallowRef<VariableData | null>(null);
const jobs = shallowRef<JobData | null>(null);
const perSecond = ref<number | null>(null);

const dialog = shallowRef<{ action: MonitorAction; session: ServerSession } | null>(null);
const acting = ref(false);
const actionError = ref<string | null>(null);

async function readStatus(): Promise<void> {
    const next = await monitorApi.status(connectionId);
    perSecond.value = rate(status.value, next);
    status.value = next;
}

/** One read of the section on screen; the header comes with the first one and with Refresh. */
async function read(force: boolean): Promise<boolean | void> {
    const current = section.value;

    try {
        switch (current) {
            case 'processes':
                processes.value = await monitorApi.processes(connectionId);
                break;
            case 'status':
                await readStatus();
                break;
            case 'variables':
                if (variables.value !== null && !force) {
                    return false;
                }
                variables.value = await monitorApi.variables(connectionId);
                break;
            case 'jobs':
                // From DB Studio itself: they show also when the server does not answer.
                jobs.value = await monitorApi.jobs(connectionId);
                return;
        }

        if (current !== 'status' && (force || status.value === null)) {
            // Only the header: its failure does not stop the section.
            await readStatus().catch(() => undefined);
        }
    } catch (exception) {
        lost.value = toApiError(exception).code === 'not_connected';
        throw exception;
    }
}

const polling = useMonitorPolling(read, active);
const { paused, reading, updatedAt, error } = polling;

watch(section, () => {
    if (active.value) {
        void polling.read();
    }
});

/** Connected again: becoming active reads by itself, unless an error had stopped it. */
function onConnected(): void {
    lost.value = false;
    if (paused.value === 'error' && active.value) {
        void polling.refresh();
    }
}

// Also when it was connected from the explorer.
watch(
    () => profile.value?.state.status,
    (now, before) => {
        if (now === 'connected' && before !== 'connected') {
            onConnected();
        }
    },
);

async function connect(): Promise<void> {
    if (await connections.connect(connectionId)) {
        onConnected();
    }
}

async function confirmAction(): Promise<void> {
    if (dialog.value === null || acting.value) {
        return;
    }

    const { action, session } = dialog.value;
    acting.value = true;
    actionError.value = null;

    try {
        await (action === 'stop' ? monitorApi.stop(connectionId, session.id, session.fingerprint) : monitorApi.kill(connectionId, session.id, session.identity));
        messages.push('info', action === 'stop' ? `Asked the server to stop the query of session ${session.number}.` : `Asked the server to end session ${session.number}.`);
    } catch (exception) {
        actionError.value = toApiError(exception).message;
    } finally {
        acting.value = false;
        dialog.value = null;
    }

    await polling.read();
}

function openDialog(action: MonitorAction, session: ServerSession): void {
    actionError.value = null;
    dialog.value = { action, session };
}

/** Once it was sent there is nothing left to cancel. */
function closeDialog(): void {
    if (!acting.value) {
        dialog.value = null;
    }
}

const headline = computed(() => {
    const now = status.value;

    if (now === null) {
        return null;
    }

    const limit = now.maxConnections === null ? '' : ` of ${now.maxConnections.toLocaleString()}`;
    const speed = perSecond.value === null ? '–' : perSecond.value.toLocaleString(undefined, { maximumFractionDigits: perSecond.value < 10 ? 1 : 0 });

    return [now.version ?? '–', `up ${duration(now.uptimeSeconds)}`, `${now.connections?.toLocaleString() ?? '–'}${limit} connections`, `${speed} ${now.counterLabel}`].join(' · ')
        + (section.value === 'status' ? '' : ` · as of ${new Date(now.readAt).toLocaleTimeString()}`);
});
const loaded = computed(() => ({ processes: processes.value, status: status.value, variables: variables.value, jobs: jobs.value })[section.value] !== null);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="monitor-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <Activity class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="truncate text-[13px] font-semibold">{{ profile ? `Monitor: ${profile.name}` : tab.title }}</h1>
                <p v-if="connected && headline" class="truncate text-[11px] text-fg-muted tabular-nums" :title="headline">{{ headline }}</p>
            </div>
            <div v-if="connected" class="ml-auto flex shrink-0 items-center gap-2 text-[12px]">
                <span v-if="updatedAt" class="text-[11px] text-fg-muted tabular-nums">Updated {{ updatedAt.toLocaleTimeString() }}</span>
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 hover:bg-hover"
                    data-action="pause"
                    @click="paused === null ? polling.pause() : void polling.refresh()"
                >
                    <component :is="paused === null ? Pause : Play" class="size-3.5" /> {{ paused === null ? 'Pause' : 'Resume' }}
                </button>
                <button type="button" class="flex h-7 items-center gap-1.5 rounded border border-line px-2.5 hover:bg-hover" data-action="refresh" @click="void polling.refresh()">
                    <RefreshCw class="size-3.5" :class="reading ? 'animate-spin' : ''" /> Refresh
                </button>
            </div>
        </header>

        <div v-if="!connected" class="flex flex-1 flex-col items-center justify-center gap-3 px-6 text-center text-[12.5px] text-fg-muted">
            <template v-if="profile">
                <p>The connection “{{ profile.name }}” is closed. Connect to see what runs on its server.</p>
                <button
                    type="button"
                    class="flex h-7 items-center gap-1.5 rounded border border-line px-3 text-fg hover:bg-hover disabled:opacity-40"
                    :disabled="connections.busy[profile.id] !== undefined"
                    data-action="connect"
                    @click="connect"
                >
                    <Plug class="size-3.5" /> Connect
                </button>
            </template>
            <p v-else>This connection no longer exists, or is not shared with you any more.</p>
        </div>

        <template v-else>
            <div class="flex shrink-0 items-center gap-1 border-b border-line px-2 py-1 text-[12px]">
                <button
                    v-for="item in SECTIONS"
                    :key="item.id"
                    type="button"
                    class="h-6 rounded px-2.5"
                    :class="section === item.id ? 'bg-hover font-semibold' : 'text-fg-muted hover:bg-hover'"
                    :aria-pressed="section === item.id"
                    :data-section="item.id"
                    @click="section = item.id"
                >
                    {{ item.label }}
                </button>
                <label v-if="section === 'processes'" class="ml-auto flex items-center gap-1.5"><input v-model="hideIdle" type="checkbox" /> Hide idle</label>
                <input
                    v-model="search[section]"
                    type="search"
                    placeholder="Search"
                    aria-label="Search"
                    class="h-6 w-48 rounded border border-line bg-surface px-2"
                    :class="section === 'processes' ? 'ml-2' : 'ml-auto'"
                />
            </div>

            <p v-if="error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert"><TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ error }}</p>
            <p v-if="actionError" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
                <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ actionError }}
            </p>
            <p v-if="paused" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">{{ PAUSED[paused] }}</p>

            <div v-if="!loaded" class="grid flex-1 place-items-center"><LoaderCircle v-if="reading" class="size-4 animate-spin text-fg-muted" /></div>
            <ProcessList v-else-if="section === 'processes'" v-model:selected="selected" :data="processes!" :search="search.processes" :hide-idle="hideIdle" @act="openDialog" />
            <template v-else-if="section === 'status'">
                <p v-if="status!.notice" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">{{ status!.notice }}</p>
                <ValueList :values="status!.values" :search="search.status" />
            </template>
            <template v-else-if="section === 'variables'">
                <p v-if="variables!.notice" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">{{ variables!.notice }}</p>
                <ValueList :values="variables!.variables" :search="search.variables" />
            </template>
            <JobList v-else :data="jobs!" :search="search.jobs" />
        </template>

        <StopDialog v-if="dialog" :action="dialog.action" :session="dialog.session" :busy="acting" @confirm="confirmAction" @cancel="closeDialog" />
    </div>
</template>
