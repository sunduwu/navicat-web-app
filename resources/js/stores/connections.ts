import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { connectionsApi } from '@/services/connections';
import { ApiError } from '@/services/http';
import { useMessagesStore } from '@/stores/messages';
import type { ConnectionProfile, ConnectionSettingsPayload, ConnectionTestResult } from '@/types';

export type ConnectionAction = 'connect' | 'disconnect' | 'reconnect' | 'test' | 'delete' | 'duplicate';

interface DialogState {
    open: boolean;
    /** null = creating a new connection. */
    profile: ConnectionProfile | null;
}

/**
 * Saved connections of the signed-in user and the actions on them. Every action goes
 * through the API; this store never holds a password beyond the dialog's form.
 */
export const useConnectionsStore = defineStore('connections', () => {
    const messages = useMessagesStore();

    const items = ref<ConnectionProfile[]>([]);
    const busy = ref<Record<number, ConnectionAction | undefined>>({});
    const dialog = ref<DialogState>({ open: false, profile: null });
    const pendingDelete = ref<ConnectionProfile | null>(null);

    const sorted = computed(() =>
        [...items.value].sort(
            (a, b) =>
                (a.folder ?? '￿').localeCompare(b.folder ?? '￿') ||
                a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }),
        ),
    );

    function hydrate(profiles: ConnectionProfile[]): void {
        items.value = profiles;
    }

    function byId(id: number): ConnectionProfile | undefined {
        return items.value.find((profile) => profile.id === id);
    }

    function upsert(profile: ConnectionProfile): void {
        const index = items.value.findIndex((candidate) => candidate.id === profile.id);

        if (index === -1) {
            items.value.push(profile);
        } else {
            items.value.splice(index, 1, profile);
        }
    }

    async function refresh(): Promise<void> {
        items.value = await connectionsApi.list();
    }

    async function run<T>(id: number, action: ConnectionAction, call: () => Promise<T>): Promise<T | undefined> {
        if (busy.value[id]) {
            return undefined;
        }

        busy.value = { ...busy.value, [id]: action };

        try {
            return await call();
        } catch (error) {
            const name = byId(id)?.name ?? `#${id}`;
            const message = error instanceof ApiError ? error.message : 'Unexpected error.';
            messages.push('error', `${name}: ${message}`);

            if (error instanceof ApiError && error.status === 404) {
                items.value = items.value.filter((profile) => profile.id !== id);
            }

            return undefined;
        } finally {
            const { [id]: _done, ...rest } = busy.value;
            busy.value = rest;
        }
    }

    async function connect(id: number): Promise<boolean> {
        const profile = await run(id, 'connect', () => connectionsApi.connect(id));

        if (profile) {
            upsert(profile);
            messages.push('success', `Connected to ${profile.name}${profile.state.serverVersion ? ` (${profile.state.serverVersion})` : ''}.`);

            return true;
        }

        // Pick up last_error saved by the server.
        await refreshOne(id);

        return false;
    }

    async function reconnect(id: number): Promise<boolean> {
        const profile = await run(id, 'reconnect', () => connectionsApi.reconnect(id));

        if (profile) {
            upsert(profile);
            messages.push('success', `Reconnected to ${profile.name}.`);

            return true;
        }

        await refreshOne(id);

        return false;
    }

    async function disconnect(id: number): Promise<void> {
        const profile = await run(id, 'disconnect', () => connectionsApi.disconnect(id));

        if (profile) {
            upsert(profile);
            messages.push('info', `Disconnected from ${profile.name}.`);
        }
    }

    async function test(id: number): Promise<ConnectionTestResult | undefined> {
        const result = await run(id, 'test', () => connectionsApi.test(id));
        const name = byId(id)?.name ?? `#${id}`;

        if (result) {
            messages.push(
                result.success ? 'success' : 'error',
                result.success
                    ? `${name}: connection successful (${result.serverVersion ?? 'unknown version'}, ${result.latencyMs ?? '?'} ms).`
                    : `${name}: ${result.message}`,
            );
            await refreshOne(id);
        }

        return result;
    }

    async function duplicate(id: number): Promise<void> {
        const copy = await run(id, 'duplicate', () => connectionsApi.duplicate(id));

        if (copy) {
            upsert(copy);
            messages.push('success', `Created ${copy.name}.`);
        }
    }

    async function remove(id: number): Promise<void> {
        const name = byId(id)?.name ?? `#${id}`;
        const done = await run(id, 'delete', async () => {
            await connectionsApi.remove(id);

            return true;
        });

        if (done) {
            items.value = items.value.filter((profile) => profile.id !== id);
            messages.push('info', `Deleted connection ${name}.`);
        }
    }

    /** Create or update from the dialog; validation errors are rethrown for the form. */
    async function save(payload: ConnectionSettingsPayload, id: number | null): Promise<ConnectionProfile> {
        const profile = id === null ? await connectionsApi.create(payload) : await connectionsApi.update(id, payload);
        upsert(profile);
        messages.push('success', id === null ? `Saved connection ${profile.name}.` : `Updated connection ${profile.name}.`);

        return profile;
    }

    async function refreshOne(id: number): Promise<void> {
        try {
            const fresh = (await connectionsApi.list()).find((profile) => profile.id === id);

            if (fresh) {
                upsert(fresh);
            }
        } catch {
            // The action's own error was already reported.
        }
    }

    async function forgetHostKey(id: number): Promise<ConnectionProfile> {
        const profile = await connectionsApi.forgetHostKey(id);
        upsert(profile);

        if (dialog.value.open && dialog.value.profile?.id === id) {
            dialog.value = { open: true, profile };
        }

        return profile;
    }

    function openCreate(): void {
        dialog.value = { open: true, profile: null };
    }

    function openEdit(id: number): void {
        const profile = byId(id);

        if (profile) {
            dialog.value = { open: true, profile };
        }
    }

    function closeDialog(): void {
        dialog.value = { open: false, profile: null };
    }

    return {
        items,
        sorted,
        busy,
        dialog,
        pendingDelete,
        hydrate,
        byId,
        refresh,
        refreshOne,
        connect,
        reconnect,
        disconnect,
        test,
        duplicate,
        remove,
        forgetHostKey,
        save,
        openCreate,
        openEdit,
        closeDialog,
    };
});
