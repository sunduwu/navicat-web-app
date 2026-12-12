import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ExportDialog from '@/components/export/ExportDialog.vue';
import { explorerApi } from '@/services/explorer';
import { exportsApi } from '@/services/exports';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useExportsStore } from '@/stores/exports';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { ExportTarget, ExportWorker } from '@/types/exports';

vi.mock('@/services/exports', () => ({
    exportsApi: { list: vi.fn(), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));
vi.mock('@/services/explorer', () => ({ explorerApi: { structure: vi.fn(), objects: vi.fn() } }));

const api = vi.mocked(exportsApi);
const explorer = vi.mocked(explorerApi);

const table: ExportTarget = { kind: 'table', connectionId: 7, database: 'shop', schema: null, table: 'orders', columns: ['id', 'customer', 'notes'] };

async function open(target: ExportTarget, worker: ExportWorker = { status: 'online', extensions: ['zip'] }) {
    api.list.mockResolvedValue({ data: [], worker });
    await useExportsStore().refresh();
    const wrapper = mount(ExportDialog, { props: { target }, attachTo: document.body });
    await flushPromises();
    const field = (name: string) => wrapper.find(`[data-field="${name}"]`);

    return {
        wrapper,
        field,
        format: (name: string) => field('format').setValue(name),
        option: (name: string) => wrapper.find(`[data-field="format"] option[value="${name}"]`),
        scope: (name: string) => wrapper.find(`[data-scope="${name}"]`),
        start: async () => {
            await wrapper.find('form').trigger('submit');
            await flushPromises();
        },
        startButton: () => wrapper.find('[data-testid="start-export"]'),
        sent: () => api.create.mock.calls.at(-1),
    };
}

describe('ExportDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        localStorage.clear();
        document.body.innerHTML = '';
        api.create.mockResolvedValue({ id: 'a', status: 'queued' } as never);
    });

    it('sends a table with the options of CSV, then opens the Exports tab', async () => {
        const { wrapper, field, start, sent } = await open(table);

        expect(wrapper.text()).toContain('shop.orders');
        await field('delimiter').setValue(';');
        await field('encoding').setValue('utf-16le');
        await field('nullText').setValue('NULL');
        await field('protectFormulas').setValue(false);
        await start();

        expect(sent()).toEqual([
            7,
            {
                database: 'shop',
                schema: null,
                format: 'csv',
                source: { kind: 'table', table: 'orders' },
                options: { header: true, encoding: 'utf-16le', delimiter: ';', nullText: 'NULL', protectFormulas: false },
            },
        ]);
        expect(wrapper.emitted('close')).toHaveLength(1);
        expect(useWorkspaceStore().activeTab?.kind).toBe('exports');
    });

    it('shows only the options of the chosen format', async () => {
        const { field, format, start, sent } = await open(table);
        const shown = () => ['header', 'encoding', 'delimiter', 'nullText', 'protectFormulas', 'layout', 'content', 'dropTables', 'targetTable'].filter((name) => field(name).exists());

        expect(shown()).toEqual(['header', 'encoding', 'delimiter', 'nullText', 'protectFormulas']);
        await format('txt');
        expect(shown()).toEqual(['header', 'encoding']);
        await format('xlsx');
        expect(shown()).toEqual(['header']);
        await format('json');
        expect(shown()).toEqual(['layout']);
        await format('sql');
        expect(shown()).toEqual(['content', 'dropTables']);
        await format('xml');
        expect(shown()).toEqual([]);
        await start();
        expect(sent()![1].options).toEqual({});
    });

    it('exports the whole structure with SQL, so columns can only be chosen for data', async () => {
        const { wrapper, field, format, start, sent } = await open(table);
        await format('sql');
        expect(wrapper.find('[data-column="notes"]').attributes('disabled')).toBeDefined();

        await field('content').setValue('data');
        expect(field('dropTables').exists()).toBe(false);
        await wrapper.find('[data-column="notes"]').setValue(false);
        await start();

        expect(sent()![1]).toMatchObject({ options: { content: 'data' }, source: { columns: ['id', 'customer'] } });
        expect(sent()![1].options).not.toHaveProperty('dropTables');
    });

    it('does not send a choice of columns made before SQL with structure was chosen', async () => {
        const { wrapper, format, start, sent } = await open(table);
        await wrapper.find('[data-column="notes"]').setValue(false);
        await format('sql');
        await start();

        expect(sent()![1].source).toEqual({ kind: 'table', table: 'orders' });
        expect(sent()![1].options).toEqual({ content: 'structure_and_data', dropTables: false });
    });

    it('exports the data only of a view', async () => {
        const { field, format, start, sent } = await open({ ...table, isView: true });
        await format('sql');
        expect(field('content').exists()).toBe(false);
        await start();

        expect(sent()![1].options).toEqual({ content: 'data' });
    });

    it('needs at least one column', async () => {
        const { wrapper, startButton, start } = await open(table);
        await wrapper.find('[data-testid="columns-none"]').trigger('click');

        expect(startButton().attributes('disabled')).toBeDefined();
        await start();
        expect(api.create).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="columns-all"]').trigger('click');
        expect(startButton().attributes('disabled')).toBeUndefined();
    });

    it('offers the current filter only when there is one', async () => {
        const plain = await open({ ...table, view: { sort: [], filter: null, search: '' } });
        expect(plain.scope('filter').exists()).toBe(false);
        plain.wrapper.unmount();

        const view = {
            sort: [{ column: 'id', direction: 'desc' as const }],
            filter: { matchAll: true, conditions: [{ column: 'customer', operator: 'eq' as const, value: 'x' }] },
            search: 'abc',
        };
        const { scope, start, sent } = await open({ ...table, view });
        expect((scope('filter').element as HTMLInputElement).checked).toBe(true);
        await start();
        expect(sent()![1].source).toEqual({ kind: 'table', table: 'orders', ...view });

        await scope('all').setValue();
        await start();
        expect(sent()![1].source).toEqual({ kind: 'table', table: 'orders', sort: view.sort });
    });

    it('exports the selected rows by their keys', async () => {
        const { scope, start, sent, wrapper } = await open({ ...table, selectedRows: 2, selectedKeys: [{ id: 1 }, { id: 2 }] });
        expect(wrapper.text()).toContain('2 selected rows');
        expect((scope('selected').element as HTMLInputElement).checked).toBe(true);
        await start();

        expect(sent()![1].source).toEqual({ kind: 'rows', table: 'orders', keys: [{ id: 1 }, { id: 2 }] });
    });

    it('explains why selected rows without a key cannot be exported', async () => {
        const { scope, wrapper } = await open({ ...table, selectedRows: 2, selectedKeys: null });

        expect(scope('selected').attributes('disabled')).toBeDefined();
        expect((scope('all').element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.text()).toContain('no primary key or unique key');
    });

    it('starts with the rows that were asked for', async () => {
        const { scope } = await open({ ...table, selectedRows: 1, selectedKeys: [{ id: 1 }], scope: 'all' });

        expect((scope('all').element as HTMLInputElement).checked).toBe(true);
    });

    it('reads the columns when they are not known', async () => {
        explorer.structure.mockResolvedValue({ columns: [{ name: 'id' }, { name: 'total' }] } as never);
        const { columns: _, ...unknown } = table;
        const { wrapper } = await open(unknown as ExportTarget);

        expect(explorer.structure).toHaveBeenCalledWith(7, 'shop', null, 'orders');
        expect(wrapper.find('[data-column="total"]').exists()).toBe(true);
    });

    it('can export all columns when their names could not be read', async () => {
        explorer.structure.mockRejectedValue(new ApiError('Connect first.', 'not_connected', 409));
        const { columns: _, ...unknown } = table;
        const { wrapper, start, sent } = await open(unknown as ExportTarget);

        expect(wrapper.text()).toContain('Connect first.');
        await start();
        expect(sent()![1].source).toEqual({ kind: 'table', table: 'orders' });
    });

    it('disables XLSX when the worker cannot write it, and not when there is no worker', async () => {
        const without = await open(table, { status: 'online', extensions: [] });
        expect(without.option('xlsx').attributes('disabled')).toBeDefined();
        expect(without.option('xlsx').text()).toContain('zip');
        expect(without.option('csv').attributes('disabled')).toBeUndefined();
        without.wrapper.unmount();

        const offline = await open(table, { status: 'offline', extensions: [] });
        expect(offline.option('xlsx').attributes('disabled')).toBeUndefined();
        expect(offline.wrapper.text()).toContain('No export worker is running');
    });

    it('cannot start when the worker lacks the database driver', async () => {
        useConnectionsStore().hydrate([{ id: 7, name: 'PG', type: 'pgsql', state: { status: 'connected' } } as unknown as ConnectionProfile]);
        const without = await open(table, { status: 'online', extensions: ['pdo_mysql', 'zip'] });
        expect(without.startButton().attributes('disabled')).toBeDefined();
        expect(without.wrapper.text()).toContain('pdo_pgsql');
        without.wrapper.unmount();

        const offline = await open(table, { status: 'offline', extensions: ['zip'] });
        expect(offline.startButton().attributes('disabled')).toBeUndefined();
    });

    it('falls back to CSV when the remembered format cannot be written', async () => {
        localStorage.setItem('dbstudio.export.format', 'xlsx');
        const { field } = await open(table, { status: 'online', extensions: [] });

        expect((field('format').element as HTMLSelectElement).value).toBe('csv');
    });

    it('remembers the last format', async () => {
        const first = await open(table);
        await first.format('json');
        await first.start();
        first.wrapper.unmount();

        const { field } = await open(table);
        expect((field('format').element as HTMLSelectElement).value).toBe('json');
    });

    it('asks for a table name when a query result becomes SQL', async () => {
        const { wrapper, field, format, start, sent, startButton } = await open({ kind: 'query', connectionId: 7, database: 'shop', sql: 'SELECT 1', name: 'Query 1' });
        expect(wrapper.find('[data-column]').exists()).toBe(false);
        expect(field('targetTable').exists()).toBe(false);

        await format('sql');
        expect(startButton().attributes('disabled')).toBeDefined();
        await field('targetTable').setValue('copy');
        await start();

        expect(sent()).toEqual([7, { database: 'shop', format: 'sql', source: { kind: 'query', sql: 'SELECT 1', name: 'Query 1' }, options: { targetTable: 'copy' } }]);
    });

    it('exports several tables, chosen from a list', async () => {
        explorer.objects.mockResolvedValue([
            { name: 'orders', kind: 'table' },
            { name: 'items', kind: 'table' },
            { name: 'totals', kind: 'view' },
        ] as never);
        const { wrapper, start, sent, startButton } = await open({ kind: 'tables', connectionId: 7, database: 'shop', schema: null });

        expect(wrapper.text()).toContain('2 of 3 selected');
        await wrapper.find('[data-table="items"]').setValue(false);
        await wrapper.find('[data-table="totals"]').setValue(true);
        await start();
        expect(sent()![1].source).toEqual({ kind: 'tables', tables: ['orders', 'totals'] });

        await wrapper.find('[data-testid="tables-none"]').trigger('click');
        expect(startButton().attributes('disabled')).toBeDefined();
    });

    it('chooses only the tables that match the search', async () => {
        explorer.objects.mockResolvedValue([
            { name: 'orders', kind: 'table' },
            { name: 'old_orders', kind: 'table' },
            { name: 'items', kind: 'table' },
        ] as never);
        const { wrapper, start, sent } = await open({ kind: 'tables', connectionId: 7, database: 'shop', schema: null });

        await wrapper.find('[data-testid="tables-none"]').trigger('click');
        await wrapper.find('[data-testid="tables-search"]').setValue('ORDER');
        expect(wrapper.find('[data-table="items"]').exists()).toBe(false);
        await wrapper.find('[data-testid="tables-all"]').trigger('click');
        await start();

        expect(sent()![1].source).toEqual({ kind: 'tables', tables: ['orders', 'old_orders'] });
    });

    it('needs zip for several files but not for one', async () => {
        explorer.objects.mockResolvedValue([
            { name: 'orders', kind: 'table' },
            { name: 'items', kind: 'table' },
        ] as never);
        const { wrapper, option, startButton } = await open({ kind: 'tables', connectionId: 7, database: 'shop', schema: null }, { status: 'online', extensions: [] });

        expect(option('csv').attributes('disabled')).toBeDefined();
        expect(option('sql').attributes('disabled')).toBeUndefined();
        expect(startButton().attributes('disabled')).toBeUndefined();

        await wrapper.find('[data-table="items"]').setValue(false);
        expect(option('csv').attributes('disabled')).toBeUndefined();
    });

    it('keeps the dialog open with the reason when the server refuses', async () => {
        api.create.mockRejectedValue(new ApiError('You already have 3 exports waiting or running.', 'too_many_exports', 422));
        const { wrapper, start } = await open(table);
        await start();

        expect(wrapper.find('[role="alert"]').text()).toContain('You already have 3 exports');
        expect(wrapper.emitted('close')).toBeUndefined();
        expect(useWorkspaceStore().activeTab).toBeNull();
    });
});
