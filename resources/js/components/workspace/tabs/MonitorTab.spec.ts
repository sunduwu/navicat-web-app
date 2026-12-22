import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import MonitorTab from '@/components/workspace/tabs/MonitorTab.vue';
import { ApiError } from '@/services/http';
import { monitorApi } from '@/services/monitor';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { ProcessData, ServerSession, StatusData } from '@/types/monitor';

vi.mock('@inertiajs/vue3', () => ({ router: {}, usePage: () => ({ props: { auth: { permissions: [] }, engines: [] } }) }));
vi.mock('@/services/monitor', () => ({
    monitorApi: { processes: vi.fn(), status: vi.fn(), variables: vi.fn(), jobs: vi.fn(), stop: vi.fn(), kill: vi.fn() },
}));

const api = vi.mocked(monitorApi);

function session(id: string, over: Partial<ServerSession> = {}): ServerSession {
    return { id, number: id, user: 'app', host: '10.0.0.4', database: 'shop', program: 'php', state: 'executing', active: true, seconds: 42, blockedBy: [], query: `SELECT ${id}`, system: false, own: false, fingerprint: `f${id}`, identity: `i${id}`, ...over };
}

function processes(sessions: ServerSession[], over: Partial<ProcessData> = {}): ProcessData {
    return { sessions, truncated: false, notice: null, stopUnavailable: null, canKill: true, ...over };
}

const status = (over: Partial<StatusData> = {}): StatusData => ({
    version: '10.4.32-MariaDB', uptimeSeconds: 90, connections: 37, maxConnections: 151, counter: 1_000, counterLabel: 'queries/s', values: [{ name: 'Questions', value: '1000' }, { name: 'Uptime', value: '90' }], notice: null, readAt: 1_000, ...over,
});

let wrapper: VueWrapper;

async function show(data: ProcessData, connected = true) {
    useConnectionsStore().hydrate([{ id: 4, name: 'Prod', type: 'mariadb', state: { status: connected ? 'connected' : 'disconnected' } } as unknown as ConnectionProfile]);
    const tab = useWorkspaceStore().open('monitor', { key: '4', title: 'Monitor: Prod', params: { connectionId: 4 } });
    api.processes.mockResolvedValue(data);
    api.status.mockResolvedValue(status());
    api.variables.mockResolvedValue({ variables: [{ name: 'port', value: '3306' }, { name: 'primary_conninfo', value: '********' }], notice: null });
    api.jobs.mockResolvedValue({ jobs: [{ kind: 'export', id: 'e1', name: 'orders', user: 'Ada', status: 'running', progress: '1,200 rows', startedAt: null }], worker: { status: 'offline', extensions: [] } });
    wrapper = mount(MonitorTab, { props: { tab }, attachTo: document.body });
    await flushPromises();
}

const rows = () => wrapper.findAll('[data-session]').map((row) => row.attributes('data-session'));
const select = (id: string) => wrapper.find(`[data-session="${id}"]`).trigger('click');
const button = (action: string) => wrapper.find<HTMLButtonElement>(`[data-action="${action}"]`);
const section = (name: string) => wrapper.find(`[data-section="${name}"]`).trigger('click').then(flushPromises);
const dialog = () => document.querySelector<HTMLElement>('[role="alertdialog"]');
const confirm = async () => {
    dialog()!.querySelector<HTMLButtonElement>('[data-action="confirm"]')!.click();
    await flushPromises();
};

describe('MonitorTab', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });
    afterEach(() => {
        wrapper.unmount();
        vi.useRealTimers();
    });

    it('offers Connect when the connection is closed, and reads nothing', async () => {
        await show(processes([]), false);
        expect(wrapper.text()).toContain('Connect');
        await vi.advanceTimersByTimeAsync(20_000);
        expect(api.processes).not.toHaveBeenCalled();
        expect(api.status).not.toHaveBeenCalled();

        const connect = vi.spyOn(useConnectionsStore(), 'connect').mockResolvedValue(true as never);
        await button('connect').trigger('click');
        expect(connect).toHaveBeenCalledWith(4);

        useConnectionsStore().hydrate([{ id: 4, name: 'Prod', type: 'mariadb', state: { status: 'connected' } } as unknown as ConnectionProfile]);
        await flushPromises();
        expect(api.processes).toHaveBeenCalledTimes(1);
    });

    it('offers Connect when the server says the connection is closed, and reads after it', async () => {
        await show(processes([session('1')]));
        api.processes.mockRejectedValueOnce(new ApiError('Not connected.', 'not_connected', 409));
        await vi.advanceTimersByTimeAsync(5_000);
        expect(button('connect').exists()).toBe(true);

        vi.spyOn(useConnectionsStore(), 'connect').mockResolvedValue(true as never);
        await button('connect').trigger('click');
        await flushPromises();
        expect(rows()).toEqual(['1']);
        expect(api.processes).toHaveBeenCalledTimes(3);
    });

    it('reads only the section on screen; the header is read once', async () => {
        await show(processes([session('1')]));
        expect(wrapper.text()).toContain('37 of 151 connections');
        await vi.advanceTimersByTimeAsync(5_000);
        expect([api.processes.mock.calls.length, api.status.mock.calls.length, api.variables.mock.calls.length, api.jobs.mock.calls.length]).toEqual([2, 1, 0, 0]);

        api.status.mockResolvedValue(status({ counter: 1_500, readAt: 11_000 }));
        await section('status');
        expect(wrapper.text()).toContain('50 queries/s');
        await vi.advanceTimersByTimeAsync(5_000);
        expect([api.processes.mock.calls.length, api.status.mock.calls.length]).toEqual([2, 3]);

        await section('jobs');
        expect(wrapper.text()).toContain('1,200 rows');
        expect(wrapper.text()).toContain('No worker is running');
    });

    it('Variables is read once, and again on Refresh; its search filters', async () => {
        await show(processes([]));
        await section('variables');
        expect(wrapper.text()).toContain('primary_conninfo');
        await vi.advanceTimersByTimeAsync(20_000);
        expect(api.variables).toHaveBeenCalledTimes(1);
        await wrapper.find('input[type="search"]').setValue('PORT');
        expect(wrapper.text()).not.toContain('primary_conninfo');

        await button('refresh').trigger('click');
        await flushPromises();
        expect(api.variables).toHaveBeenCalledTimes(2);
        await section('processes');
        await section('variables');
        expect(api.variables).toHaveBeenCalledTimes(2);
    });

    it('shows the whole query of the selected row, as text', async () => {
        const query = `SELECT '<img src=x onerror=alert(1)>' ${'x'.repeat(2_000)} END`;
        await show(processes([session('1', { query })]));
        await select('1');
        expect(wrapper.find('[data-testid="session-query"]').text()).toBe(query);
        expect(wrapper.find('img').exists()).toBe(false);
    });

    it('Hide idle and the search filter the rows; an idle session that blocks another stays', async () => {
        await show(processes([session('1', { blockedBy: ['3'] }), session('2', { active: false, state: 'idle' }), session('3', { active: false, state: 'idle in transaction' }), session('4', { user: 'Admin' })]));
        expect(rows()).toEqual(['1', '2', '3', '4']);
        await wrapper.find('input[type="checkbox"]').setValue(true);
        expect(rows()).toEqual(['1', '3', '4']);
        await wrapper.find('input[type="search"]').setValue('admin');
        expect(rows()).toEqual(['4']);
    });

    it('Stop and Kill are disabled for system and own sessions, and without server.kill', async () => {
        await show(processes([session('1'), session('2', { system: true }), session('3', { own: true })]));
        expect(button('stop').element.disabled).toBe(true);
        await select('1');
        expect([button('stop').element.disabled, button('kill').element.disabled]).toEqual([false, false]);
        for (const id of ['2', '3']) {
            await select(id);
            expect([button('stop').element.disabled, button('kill').element.disabled]).toEqual([true, true]);
        }

        api.processes.mockResolvedValue(processes([session('1')], { canKill: false }));
        await button('refresh').trigger('click');
        await flushPromises();
        await select('1');
        expect([button('stop').element.disabled, button('kill').element.disabled]).toEqual([true, true]);
        expect(button('kill').attributes('title')).toContain('Stop queries and sessions');
    });

    it('Stop Query is disabled with the engine’s reason, and for a session that runs nothing', async () => {
        const reason = 'SQL Server cannot stop one query. Kill the session instead.';
        await show(processes([session('1'), session('2', { active: false })], { stopUnavailable: reason }));
        await select('1');
        expect([button('stop').element.disabled, button('stop').attributes('title'), button('kill').element.disabled]).toEqual([true, reason, false]);

        api.processes.mockResolvedValue(processes([session('2', { active: false })]));
        await vi.advanceTimersByTimeAsync(5_000);
        await select('2');
        expect([button('stop').element.disabled, button('kill').element.disabled]).toEqual([true, false]);
    });

    it('the dialog names the session and says what happens; confirming sends the fingerprint and reads again', async () => {
        await show(processes([session('812')]));
        await select('812');
        await button('stop').trigger('click');
        expect(dialog()!.textContent).toContain('The query is interrupted. The session stays open.');
        for (const text of ['812', 'app', '10.0.0.4', 'SELECT 812']) {
            expect(dialog()!.textContent).toContain(text);
        }

        api.stop.mockResolvedValue(undefined);
        await confirm();
        expect(api.stop).toHaveBeenCalledWith(4, '812', 'f812');
        expect(dialog()).toBeNull();
        expect(api.processes).toHaveBeenCalledTimes(2);

        await button('kill').trigger('click');
        expect(dialog()!.textContent).toContain('The session is closed and its open transaction is rolled back. Its program may show an error.');
        await confirm();
        expect(api.kill).toHaveBeenCalledWith(4, '812', 'i812');
    });

    it('a refused stop shows the server’s message', async () => {
        await show(processes([session('812')]));
        await select('812');
        await button('stop').trigger('click');
        api.stop.mockRejectedValue(new ApiError('This session now runs another query. Nothing was stopped.', 'query_changed', 409));
        await confirm();
        expect(wrapper.text()).toContain('This session now runs another query. Nothing was stopped.');
        expect(api.processes).toHaveBeenCalledTimes(2);
    });

    it('keeps the selection across refreshes, and drops it when the session ended', async () => {
        await show(processes([session('1'), session('2')]));
        await select('2');
        api.processes.mockResolvedValue(processes([session('2', { query: 'SELECT now' }), session('1')]));
        await vi.advanceTimersByTimeAsync(5_000);
        expect(wrapper.find('[data-testid="session-query"]').text()).toBe('SELECT now');

        api.processes.mockResolvedValue(processes([session('1')]));
        await vi.advanceTimersByTimeAsync(5_000);
        expect(wrapper.find('[data-testid="session-query"]').exists()).toBe(false);
        expect(button('kill').element.disabled).toBe(true);
    });

    it('an open dialog keeps the query it was opened for', async () => {
        await show(processes([session('812')]));
        await select('812');
        await button('stop').trigger('click');
        api.processes.mockResolvedValue(processes([session('812', { query: 'DROP TABLE x', fingerprint: 'other' })]));
        await vi.advanceTimersByTimeAsync(5_000);
        expect(dialog()!.textContent).toContain('SELECT 812');
        api.stop.mockResolvedValue(undefined);
        await confirm();
        expect(api.stop).toHaveBeenCalledWith(4, '812', 'f812');
    });

    it('shows the background jobs and the processes also when the status cannot be read', async () => {
        await show(processes([session('1')]));
        api.status.mockRejectedValue(new ApiError('Lost connection', 'query_failed', 422));
        await button('refresh').trigger('click');
        await flushPromises();
        expect(rows()).toEqual(['1']);
        expect(wrapper.text()).not.toContain('Not refreshing');

        await wrapper.find('[data-section="jobs"]').trigger('click');
        await button('refresh').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('orders');
        expect(api.status).toHaveBeenCalledTimes(2);
    });

    it('a dialog cannot be cancelled once its action was sent', async () => {
        await show(processes([session('812')]));
        await select('812');
        await button('kill').trigger('click');
        api.kill.mockReturnValue(new Promise(() => {}));
        await confirm();
        dialog()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await flushPromises();
        expect(dialog()).not.toBeNull();
        expect(Array.from(dialog()!.querySelectorAll('button')).every((item) => item.disabled)).toBe(true);
    });

    it('keeps the last rows after an error and marks them as old; Pause and Resume', async () => {
        await show(processes([session('1')], { notice: 'Only your own sessions.' }));
        expect(wrapper.text()).toContain('Only your own sessions.');
        api.processes.mockRejectedValueOnce(new ApiError('Lost connection', 'query_failed', 422));
        await vi.advanceTimersByTimeAsync(5_000);
        expect(wrapper.text()).toContain('Lost connection');
        expect(wrapper.text()).toContain('Not refreshing');
        expect(rows()).toEqual(['1']);

        await button('refresh').trigger('click');
        await flushPromises();
        expect(wrapper.text()).not.toContain('Lost connection');
        await button('pause').trigger('click');
        const reads = api.processes.mock.calls.length;
        await vi.advanceTimersByTimeAsync(20_000);
        expect(api.processes).toHaveBeenCalledTimes(reads);
        await button('pause').trigger('click');
        await flushPromises();
        expect(api.processes).toHaveBeenCalledTimes(reads + 1);
    });
});
