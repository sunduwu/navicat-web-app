import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ExportsTab from '@/components/workspace/tabs/ExportsTab.vue';
import { exportsApi } from '@/services/exports';
import type { DataExport, ExportWorker } from '@/types/exports';

vi.mock('@/services/exports', () => ({
    exportsApi: { list: vi.fn(), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

const api = vi.mocked(exportsApi);

function item(overrides: Partial<DataExport> = {}): DataExport {
    return {
        id: 'a',
        name: 'orders',
        fileName: 'orders.csv',
        connectionId: 7,
        connectionName: 'Local',
        format: 'csv',
        status: 'running',
        tablesTotal: 1,
        tablesDone: 0,
        rowsWritten: 420000,
        rowsEstimate: 1250000,
        bytesWritten: 38 * 1024 * 1024,
        warnings: [],
        error: null,
        cancelRequested: false,
        silentSeconds: 1,
        createdAt: '2026-12-13T01:00:00+00:00',
        finishedAt: null,
        expiresAt: null,
        ...overrides,
    };
}

async function show(items: DataExport[], worker: ExportWorker['status'] = 'online') {
    api.list.mockResolvedValue({ data: items, worker: { status: worker, extensions: ['zip'] } });
    const wrapper = mount(ExportsTab, { props: { tab: { id: 'exports:exports', kind: 'exports', title: 'Exports', params: {} } } });
    await flushPromises();

    return {
        wrapper,
        row: (id: string) => wrapper.find(`[data-export="${id}"]`),
        text: (id: string) => wrapper.find(`[data-export="${id}"]`).text().replace(/\s+/g, ' '),
        buttons: (id: string) => wrapper.findAll(`[data-export="${id}"] [data-action]`).map((button) => button.attributes('data-action')),
    };
}

describe('ExportsTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('shows the progress of a running export', async () => {
        const { text, buttons } = await show([item()]);

        expect(text('a')).toContain('420,000 of ~1,250,000 rows');
        expect(text('a')).toContain('38.0 MB');
        expect(buttons('a')).toEqual(['cancel']);
    });

    it('shows the tables of an export of several', async () => {
        const { text } = await show([
            item({ id: 'a', tablesTotal: 8, tablesDone: 3, rowsEstimate: null }),
            item({ id: 'b', status: 'completed', fileName: 'shop.zip', tablesTotal: 8, tablesDone: 8, rowsWritten: 91204 }),
        ]);

        expect(text('a')).toContain('3 of 8 tables, 420,000 rows');
        expect(text('b')).toContain('8 tables, 91,204 rows');
    });

    it('says that no worker is running, on waiting exports only', async () => {
        const { wrapper, text } = await show([item({ id: 'a', status: 'queued' }), item({ id: 'b' }), item({ id: 'c', status: 'completed' })], 'offline');
        expect(wrapper.text()).toContain('docs/phase-7a-export.md');

        expect(text('a')).toContain('Waiting: no export worker is running');
        expect(text('b')).not.toContain('no export worker');
        expect(text('c')).not.toContain('no export worker');
    });

    it('does not blame the worker when it is only busy', async () => {
        const { text } = await show([item({ status: 'queued' })], 'busy');

        expect(text('a')).not.toContain('no export worker');
        expect(text('a')).toContain('Waiting');
    });

    it('warns when a running export has been silent for two minutes', async () => {
        const { text } = await show([item({ id: 'a', silentSeconds: 119 }), item({ id: 'b', silentSeconds: 125 })]);

        expect(text('a')).not.toContain('No progress');
        expect(text('b')).toContain('No progress for 2 min: the worker may have stopped. Cancel to end it.');
    });

    it('offers the buttons that fit each status', async () => {
        const { buttons, row } = await show([
            item({ id: 'queued', status: 'queued' }),
            item({ id: 'stopping', cancelRequested: true }),
            item({ id: 'completed', status: 'completed' }),
            item({ id: 'failed', status: 'failed', error: { code: 'x', message: 'Row 812, "notes": too long for Excel.' } }),
            item({ id: 'cancelled', status: 'cancelled' }),
            item({ id: 'expired', status: 'expired' }),
        ]);

        expect(buttons('queued')).toEqual(['cancel']);
        expect(row('stopping').find('[data-action="cancel"]').attributes('disabled')).toBeDefined();
        expect(buttons('completed')).toEqual(['download', 'delete']);
        expect(buttons('failed')).toEqual(['delete']);
        expect(buttons('cancelled')).toEqual(['delete']);
        expect(buttons('expired')).toEqual(['delete']);
        expect(row('completed').find('[data-action="download"]').attributes('href')).toBe('/api/exports/completed/download');
        expect(row('failed').text()).toContain('Row 812, "notes": too long for Excel.');
    });

    it('lists the warnings', async () => {
        const { text } = await show([item({ status: 'completed', warnings: ['Triggers were left out: orders.', '3 characters became "?".'] })]);

        expect(text('a')).toContain('Triggers were left out: orders.');
        expect(text('a')).toContain('3 characters became "?".');
    });

    it('cancels and deletes', async () => {
        api.cancel.mockResolvedValue(item({ cancelRequested: true }));
        api.remove.mockResolvedValue(undefined);
        const { row } = await show([item(), item({ id: 'b', status: 'failed' })]);

        await row('a').find('[data-action="cancel"]').trigger('click');
        await row('b').find('[data-action="delete"]').trigger('click');
        await flushPromises();

        expect(api.cancel).toHaveBeenCalledWith('a');
        expect(api.remove).toHaveBeenCalledWith('b');
        expect(row('b').exists()).toBe(false);
    });

    it('says when there is nothing yet', async () => {
        const { wrapper } = await show([]);

        expect(wrapper.text()).toContain('No exports yet');
    });
});
