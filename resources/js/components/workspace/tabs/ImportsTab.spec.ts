import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ImportsTab from '@/components/workspace/tabs/ImportsTab.vue';
import { importsApi } from '@/services/imports';
import type { ExportWorker } from '@/types/exports';
import type { DataImport } from '@/types/imports';

vi.mock('@/services/imports', () => ({
    importsApi: { list: vi.fn(), get: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

const api = vi.mocked(importsApi);

function item(overrides: Partial<DataImport> = {}): DataImport {
    return {
        id: 'a',
        name: 'people.csv',
        connectionId: 7,
        connectionName: 'Local',
        format: 'csv',
        positionName: 'line',
        status: 'running',
        target: { database: 'shop', schema: null, table: 'people' },
        fileBytes: 1000,
        receivedBytes: 1000,
        bytesRead: 420,
        rows: { read: 4200, inserted: 4100, updated: 0, kept: 0, bad: 0 },
        statementsRun: 0,
        warnings: [],
        error: null,
        hasRejectedRows: false,
        cancelRequested: false,
        silentSeconds: 1,
        createdAt: '2026-12-18T01:00:00+00:00',
        finishedAt: null,
        expiresAt: null,
        ...overrides,
    };
}

async function show(items: DataImport[], worker: ExportWorker['status'] = 'online') {
    api.list.mockResolvedValue({ data: items, worker: { status: worker, extensions: [] } });
    const wrapper = mount(ImportsTab, { props: { tab: { id: 'imports:imports', kind: 'imports', title: 'Imports', params: {} } } });
    await flushPromises();

    return {
        wrapper,
        row: (id: string) => wrapper.find(`[data-import="${id}"]`),
        text: (id: string) => wrapper.find(`[data-import="${id}"]`).text().replace(/\s+/g, ' '),
        buttons: (id: string) => wrapper.findAll(`[data-import="${id}"] [data-action]`).map((button) => button.attributes('data-action')),
    };
}

describe('ImportsTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('shows a running import in percent of the file, and an XLSX file in rows', async () => {
        const { text, buttons } = await show([item(), item({ id: 'x', name: 'book.xlsx', format: 'xlsx', positionName: 'row' })]);

        expect(text('a')).toContain('42%');
        expect(text('a')).toContain('shop.people');
        expect(text('x')).toContain('4,200 rows read');
        expect(text('x')).not.toContain('%');
        expect(buttons('a')).toEqual(['cancel']);
    });

    it('shows the counts of a finished import, its rejected rows and its bad rows', async () => {
        const done = item({ status: 'completed', rows: { read: 10, inserted: 6, updated: 1, kept: 0, bad: 3 }, hasRejectedRows: true, warnings: ['1 record has a field that was not in the inspected rows.'] });
        api.get.mockResolvedValue({ ...done, inspection: null, badRows: [{ position: 4, column: 'born', reason: '“31/02/2024” is not a date.' }] });
        const { text, buttons, row } = await show([done]);

        expect(text('a')).toContain('6 rows inserted, 1 updated, 3 skipped');
        expect(text('a')).toContain('1 record has a field');
        expect(buttons('a')).toEqual(['bad-rows', 'rejected', 'delete']);
        expect(row('a').find('[data-action="rejected"]').attributes('href')).toBe('/api/imports/a/rejected');

        await row('a').find('[data-action="bad-rows"]').trigger('click');
        await flushPromises();

        expect(api.get).toHaveBeenCalledWith('a');
        expect(text('a')).toContain('line 4');
        expect(text('a')).toContain('born');
        expect(text('a')).toContain('“31/02/2024” is not a date.');
    });

    it('says that nothing was imported when rows failed, but not for an SQL file', async () => {
        const { text } = await show([
            item({ status: 'failed', rows: { read: 10, inserted: 0, updated: 0, kept: 0, bad: 2 }, error: { code: 'bad_rows', message: '2 rows could not be imported.' } }),
            item({ id: 's', name: 'dump.sql', format: 'sql', status: 'failed', statementsRun: 3, error: { code: 'statement_failed', message: 'Statement 4 on line 9 failed.' } }),
        ]);

        expect(text('a')).toContain('Nothing was imported.');
        expect(text('a')).toContain('2 rows could not be imported.');
        expect(text('s')).not.toContain('Nothing was imported.');
        expect(text('s')).toContain('3 statements run');
    });

    it('cancels and deletes', async () => {
        api.cancel.mockResolvedValue(item({ cancelRequested: true }));
        api.remove.mockResolvedValue();
        const { row, wrapper } = await show([item(), item({ id: 'b', status: 'cancelled' })]);

        await row('a').find('[data-action="cancel"]').trigger('click');
        await row('b').find('[data-action="delete"]').trigger('click');
        await flushPromises();

        expect(api.cancel).toHaveBeenCalledWith('a');
        expect(api.remove).toHaveBeenCalledWith('b');
        expect(wrapper.find('[data-import="b"]').exists()).toBe(false);
        expect(wrapper.find('[data-import="a"]').text()).toContain('Cancelling…');
    });

    it('says when no worker is running', async () => {
        const { text, wrapper } = await show([item({ status: 'queued', bytesRead: 0 })], 'offline');

        expect(text('a')).toContain('Waiting: no import worker is running');
        expect(wrapper.text()).toContain('docs/phase-7b-import.md');
    });
});
