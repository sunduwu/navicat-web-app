import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import TableDataTab from '@/components/workspace/tabs/TableDataTab.vue';
import { useContextMenu } from '@/composables/useContextMenu';
import type { RowChanges, RowRef } from '@/composables/useRowChanges';
import { dataApi } from '@/services/data';
import { ApiError } from '@/services/http';
import { importsApi } from '@/services/imports';
import { useConnectionsStore } from '@/stores/connections';
import { useExportsStore } from '@/stores/exports';
import { useImportsStore } from '@/stores/imports';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { TablePage } from '@/types/data';
import type { MenuActionItem } from '@/types/menu';
import type { WorkspaceTab } from '@/types/workspace';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { permissions: ['records.modify', 'data.export', 'data.import'] } } }),
}));

vi.mock('@/services/exports', () => ({
    exportsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: ['zip'] } })), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

vi.mock('@/services/imports', () => ({
    importsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: [] } })), cancel: vi.fn(), remove: vi.fn() },
}));

vi.mock('@/services/data', () => ({
    dataApi: { rows: vi.fn(), count: vi.fn(), preview: vi.fn(), apply: vi.fn() },
}));

// AG Grid is not under test here: the stub exposes what the tab passes to it.
const gridApi = { selected: vi.fn((): RowRef[] => []), focusRow: vi.fn(), stopEditing: vi.fn(), autoSize: vi.fn() };

vi.mock('@/components/datagrid/TableDataGrid.vue', () => ({
    __esModule: true,
    default: {
        name: 'TableDataGrid',
        props: ['columns', 'rows', 'changes', 'editing', 'orderBy', 'firstRowNumber', 'canSort', 'failedRow'],
        emits: ['sort', 'filterBy', 'deleteRows'],
        setup(_: unknown, { expose }: { expose: (api: object) => void }) {
            expose(gridApi);
        },
        template: '<div data-testid="grid" />',
    },
}));

const api = vi.mocked(dataApi);

const tab: WorkspaceTab = {
    id: 'data:x',
    kind: 'data',
    title: 'shop.items',
    params: { connectionId: 7, database: 'shop', schema: null, table: 'items', objectKind: 'table' },
};

function page(overrides: Partial<TablePage> = {}): TablePage {
    return {
        table: { database: 'shop', schema: null, name: 'items', kind: 'table' },
        columns: [
            { name: 'id', dataType: 'int', nullable: false, default: null, autoIncrement: true, primaryKey: true, generated: false, binary: false, readOnly: null },
            { name: 'name', dataType: 'varchar(50)', nullable: false, default: null, autoIncrement: false, primaryKey: false, generated: false, binary: false, readOnly: null },
        ],
        rows: [
            [1, 'apple'],
            [2, 'banana'],
        ],
        page: 1,
        perPage: 500,
        hasMore: true,
        rowEstimate: 1200,
        orderBy: [{ column: 'id', direction: 'asc' }],
        key: ['id'],
        editing: { insert: true, update: true, delete: true, reason: null },
        timeMs: 3,
        ...overrides,
    };
}

function hydrateConnection(): void {
    useConnectionsStore().hydrate([
        {
            id: 7,
            name: 'Local MariaDB',
            type: 'mariadb',
            supportsSchemas: false,
            state: { status: 'connected', connectedAt: null, lastActivityAt: null, serverVersion: null, encrypted: false },
        } as unknown as ConnectionProfile,
    ]);
}

async function mountActive() {
    const workspace = useWorkspaceStore();
    workspace.tabs = [tab];
    workspace.activeId = tab.id;

    const wrapper = mount(TableDataTab, { props: { tab }, attachTo: document.body });
    await flushPromises();

    return wrapper;
}

function gridChanges(wrapper: Awaited<ReturnType<typeof mountActive>>): RowChanges {
    return wrapper.findComponent({ name: 'TableDataGrid' }).props('changes') as RowChanges;
}

function button(wrapper: Awaited<ReturnType<typeof mountActive>>, text: string) {
    const found = wrapper.findAll('button').find((candidate) => candidate.text().includes(text));

    if (!found) {
        throw new Error(`No button “${text}”`);
    }

    return found;
}

describe('TableDataTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
        hydrateConnection();
    });

    it('loads the first page and shows where it is', async () => {
        api.rows.mockResolvedValue(page());
        const wrapper = await mountActive();

        expect(api.rows).toHaveBeenCalledWith(7, { database: 'shop', schema: null, table: 'items' }, expect.objectContaining({ page: 1, perPage: 500 }), false);
        expect(wrapper.find('[data-testid="grid"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Rows 1–2 of ~1,200');
    });

    it('pages, sorts and searches on the server', async () => {
        api.rows.mockResolvedValue(page());
        const wrapper = await mountActive();

        await wrapper.find('[aria-label="Next page"]').trigger('click');
        await flushPromises();
        expect(api.rows.mock.lastCall?.[2]).toMatchObject({ page: 2 });

        wrapper.findComponent({ name: 'TableDataGrid' }).vm.$emit('sort', 'name');
        await flushPromises();
        expect(api.rows.mock.lastCall?.[2]).toMatchObject({ page: 1, sort: [{ column: 'name', direction: 'asc' }] });

        await wrapper.find('input[aria-label="Search all columns"]').setValue('  app ');
        await wrapper.find('form[role="search"]').trigger('submit');
        await flushPromises();
        expect(api.rows.mock.lastCall?.[2]).toMatchObject({ search: 'app' });
    });

    it('clears the search from the clear button and with Escape', async () => {
        api.rows.mockResolvedValue(page());
        const wrapper = await mountActive();
        const input = wrapper.find('input[aria-label="Search all columns"]');

        await input.setValue('app');
        await wrapper.find('form[role="search"]').trigger('submit');
        await flushPromises();
        await wrapper.find('button[title="Clear the search"]').trigger('click');
        await flushPromises();
        expect(api.rows.mock.lastCall?.[2]).toMatchObject({ search: '' });

        await input.setValue('pear');
        await wrapper.find('form[role="search"]').trigger('submit');
        await flushPromises();
        await input.trigger('keydown', { key: 'Escape' });
        await flushPromises();
        expect(api.rows.mock.lastCall?.[2]).toMatchObject({ search: '' });
        expect((input.element as HTMLInputElement).value).toBe('');
    });

    it('filters by a cell value from the grid', async () => {
        api.rows.mockResolvedValue(page());
        const wrapper = await mountActive();

        wrapper.findComponent({ name: 'TableDataGrid' }).vm.$emit('filterBy', 'name', 'apple');
        await flushPromises();

        expect(api.rows.mock.lastCall?.[2]).toMatchObject({
            filter: { matchAll: true, conditions: [{ column: 'name', operator: 'eq', value: 'apple' }] },
        });
        expect(wrapper.findAll('[data-testid="filter-condition"]')).toHaveLength(1);
    });

    it('blocks paging while edits are pending', async () => {
        api.rows.mockResolvedValue(page());
        const wrapper = await mountActive();

        gridChanges(wrapper).setCell({ kind: 'existing', index: 0 }, 1, 'Apple');
        await flushPromises();

        expect(wrapper.find('[aria-label="Next page"]').attributes('disabled')).toBeDefined();
        expect(button(wrapper, 'Apply (1)').attributes('disabled')).toBeUndefined();
    });

    it('reviews the SQL, then applies the changes and reloads', async () => {
        api.rows.mockResolvedValue(page());
        api.preview.mockResolvedValue(["UPDATE `items` SET `name` = 'Apple' WHERE `id` = 1"]);
        api.apply.mockResolvedValue({ inserted: 0, updated: 1, deleted: 0, timeMs: 4 });
        const wrapper = await mountActive();

        gridChanges(wrapper).setCell({ kind: 'existing', index: 0 }, 1, 'Apple');
        await flushPromises();
        await wrapper.find('[data-testid="apply-changes"]').trigger('click');
        await flushPromises();

        expect(api.preview).toHaveBeenCalledWith(7, expect.anything(), [{ type: 'update', key: { id: 1 }, values: { name: 'Apple' } }]);
        expect(wrapper.find('[data-testid="changes-preview"]').text()).toContain("SET `name` = 'Apple'");
        expect(api.apply).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        expect(api.apply).toHaveBeenCalledTimes(1);
        expect(api.rows).toHaveBeenCalledTimes(2);
        expect(gridChanges(wrapper).dirty.value).toBe(false);
    });

    it('keeps the edits and points at the failed change when applying fails', async () => {
        api.rows.mockResolvedValue(page());
        api.preview.mockResolvedValue(['DELETE …', 'UPDATE …']);
        api.apply.mockRejectedValue(new ApiError('Column “name” cannot be NULL.', 'statement_failed', 422, {}, { index: 1, sqlState: '23000' }));
        const wrapper = await mountActive();
        const changes = gridChanges(wrapper);

        changes.deleteRows([{ kind: 'existing', index: 1 }]);
        changes.setCell({ kind: 'existing', index: 0 }, 1, null);
        await flushPromises();
        await wrapper.find('[data-testid="apply-changes"]').trigger('click');
        await flushPromises();
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain('Nothing was saved. Column “name” cannot be NULL.');
        expect(wrapper.findComponent({ name: 'TableDataGrid' }).props('failedRow')).toEqual({ kind: 'existing', index: 0 });
        expect(gridChanges(wrapper).count.value).toBe(2);
    });

    it('a read share offers no import even when the role could import', async () => {
        useConnectionsStore().hydrate([
            {
                id: 7,
                name: 'Shared MariaDB',
                type: 'mariadb',
                supportsSchemas: false,
                access: 'read',
                ownerName: 'Olive',
                permissions: ['structure.view', 'sql.execute', 'data.export'],
                state: { status: 'connected', connectedAt: null, lastActivityAt: null, serverVersion: null, encrypted: false },
            } as unknown as ConnectionProfile,
        ]);
        api.rows.mockResolvedValue(page({ editing: { insert: false, update: false, delete: false, reason: 'This connection is shared with you read-only.' } }));
        const wrapper = await mountActive();

        expect(button(wrapper, 'Import').attributes('disabled')).toBeDefined();
        expect(button(wrapper, 'Import').attributes('title')).toContain('Import data');
        expect(button(wrapper, 'Export').exists()).toBe(true);
    });

    it('shows why a table cannot be edited', async () => {
        api.rows.mockResolvedValue(page({ key: null, editing: { insert: false, update: false, delete: false, reason: 'Views are read-only.' } }));
        const wrapper = await mountActive();

        expect(wrapper.text()).toContain('Read-only');
        expect(button(wrapper, 'Add Row').attributes('disabled')).toBeDefined();
    });

    it('asks before closing the tab with pending edits', async () => {
        api.rows.mockResolvedValue(page());
        const wrapper = await mountActive();
        const workspace = useWorkspaceStore();

        gridChanges(wrapper).addRow();
        workspace.close(tab.id);

        expect(workspace.tabs).toHaveLength(1);
        expect(workspace.pendingClose?.message).toContain('1 unsaved row change');

        workspace.confirmPendingClose();
        expect(workspace.tabs).toHaveLength(0);
    });

    describe('export', () => {
        async function exportMenu(wrapper: Awaited<ReturnType<typeof mountActive>>): Promise<MenuActionItem[]> {
            await button(wrapper, 'Export').trigger('click');

            return useContextMenu().state.items.filter((entry): entry is MenuActionItem => entry.type === 'item');
        }

        const choose = (items: MenuActionItem[], label: string): void => items.find((entry) => entry.label === label)!.action!();

        beforeEach(() => gridApi.selected.mockReturnValue([]));

        it('keeps CSV and JSON of this page, and passes the view to the dialog', async () => {
            api.rows.mockResolvedValue(page());
            const wrapper = await mountActive();
            await wrapper.find('[aria-label="Search all columns"]').setValue('app');
            await wrapper.find('form[role="search"]').trigger('submit');
            await flushPromises();
            const items = await exportMenu(wrapper);

            expect(items.map((entry) => entry.label)).toEqual(['CSV', 'JSON', 'All Rows…', 'More Formats…']);
            choose(items, 'More Formats…');
            expect(useExportsStore().dialog).toEqual({
                kind: 'table',
                connectionId: 7,
                database: 'shop',
                schema: null,
                table: 'items',
                isView: false,
                columns: ['id', 'name'],
                view: { sort: [], filter: null, search: 'app' },
                selectedRows: 0,
                selectedKeys: [],
            });

            choose(items, 'All Rows…');
            expect(useExportsStore().dialog).toMatchObject({ scope: 'all' });
        });

        it('passes the saved keys of the selected rows, never pending edits', async () => {
            api.rows.mockResolvedValue(page());
            const wrapper = await mountActive();
            gridChanges(wrapper).setCell({ kind: 'existing', index: 1 }, 0, '99');
            const added = gridChanges(wrapper).addRow();
            gridApi.selected.mockReturnValue([{ kind: 'existing', index: 1 }, added]);
            choose(await exportMenu(wrapper), 'More Formats…');

            expect(useExportsStore().dialog).toMatchObject({ selectedRows: 1, selectedKeys: [{ id: 2 }] });
            expect(JSON.stringify(useExportsStore().dialog)).not.toContain('99');
        });

        it('says that selected rows cannot be identified without a key', async () => {
            api.rows.mockResolvedValue(page({ key: null }));
            const wrapper = await mountActive();
            gridApi.selected.mockReturnValue([{ kind: 'existing', index: 0 }]);
            choose(await exportMenu(wrapper), 'More Formats…');

            expect(useExportsStore().dialog).toMatchObject({ selectedRows: 1, selectedKeys: null });
        });

        it('can export all rows when this page has none', async () => {
            api.rows.mockResolvedValue(page({ rows: [] }));
            const items = await exportMenu(await mountActive());

            expect(items.find((entry) => entry.label === 'CSV')!.disabled).toBe(true);
            expect(items.find((entry) => entry.label === 'All Rows…')!.disabled).toBeFalsy();
        });
    });

    describe('import', () => {
        it('opens the import wizard for the table', async () => {
            api.rows.mockResolvedValue(page());
            const wrapper = await mountActive();

            await button(wrapper, 'Import').trigger('click');

            expect(useImportsStore().wizard).toEqual({ kind: 'table', connectionId: 7, database: 'shop', schema: null, table: 'items' });
        });

        it('offers a refresh when an import into the table completes', async () => {
            api.rows.mockResolvedValue(page());
            const wrapper = await mountActive();
            const imported = (status: string, table = 'items') => ({
                data: [{ id: 'i1', name: 'items.csv', connectionId: 7, format: 'csv', status, target: { database: 'shop', schema: null, table }, rows: { read: 1, inserted: 1, updated: 0, kept: 0, bad: 0 }, warnings: [], error: null }],
                worker: { status: 'online', extensions: [] },
            });
            const imports = useImportsStore();
            vi.mocked(importsApi.list).mockResolvedValue(imported('running') as never);
            await imports.refresh();
            imports.startWatching();
            await flushPromises();
            vi.mocked(importsApi.list).mockResolvedValue(imported('completed') as never);
            await imports.refresh();
            await flushPromises();
            imports.stopWatching();

            expect(wrapper.find('[data-testid="imported"]').text()).toContain('Rows were imported into this table');
            api.rows.mockClear();
            await wrapper.find('[data-testid="imported"] button').trigger('click');
            await flushPromises();

            expect(api.rows).toHaveBeenCalledTimes(1);
            expect(wrapper.find('[data-testid="imported"]').exists()).toBe(false);
        });
    });
});
