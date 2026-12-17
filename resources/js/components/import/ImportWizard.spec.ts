import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ImportWizard from '@/components/import/ImportWizard.vue';
import { importsApi } from '@/services/imports';
import { schemaApi } from '@/services/schema';
import { useConnectionsStore } from '@/stores/connections';
import { useImportsStore } from '@/stores/imports';
import type { DataImport, DataImportDetail, ImportInspection, ImportTarget } from '@/types/imports';
import type { SchemaPlan } from '@/types/schema';

vi.mock('@/services/imports', () => ({
    importsApi: { list: vi.fn(), create: vi.fn(), append: vi.fn(), get: vi.fn(), inspect: vi.fn(), start: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));
vi.mock('@/services/schema', () => ({ schemaApi: { preview: vi.fn() } }));

const api = vi.mocked(importsApi);
const schema = vi.mocked(schemaApi);

function item(overrides: Partial<DataImport> = {}): DataImport {
    return {
        id: 'i1',
        name: 'people.csv',
        connectionId: 7,
        connectionName: 'Local',
        format: 'csv',
        positionName: 'line',
        status: 'uploading',
        target: { database: 'shop', schema: null, table: 'people' },
        fileBytes: 10,
        receivedBytes: 10,
        bytesRead: 0,
        rows: { read: 0, inserted: 0, updated: 0, kept: 0, bad: 0 },
        statementsRun: 0,
        warnings: [],
        error: null,
        hasRejectedRows: false,
        cancelRequested: false,
        silentSeconds: null,
        createdAt: '2026-12-18T01:00:00+00:00',
        finishedAt: null,
        expiresAt: null,
        ...overrides,
    };
}

const column = (name: string, overrides: object = {}) => ({ name, dataType: 'varchar(50)', kind: 'text', nullable: true, hasDefault: false, generated: false, ...overrides });

const people: ImportInspection = {
    fields: [
        { name: 'Full Name', type: 'text', maxLength: 4, nullable: false, suggestedType: null },
        { name: 'id', type: 'integer', maxLength: 1, nullable: false, suggestedType: null },
    ],
    rows: [['José', '1']],
    sheets: [],
    table: { columns: [column('id', { dataType: 'int', kind: 'integer', nullable: false }), column('full_name'), column('total', { generated: true })], keys: [['id']], transactional: true, version: 'v1' },
    badRows: [],
    error: null,
};

const ready = (inspection: ImportInspection | null, overrides: Partial<DataImport> = {}): DataImportDetail => ({ ...item({ status: 'ready', ...overrides }), inspection, badRows: [] });

const plan = (hash: string): SchemaPlan => ({ statements: [`CREATE TABLE people (${hash})`], warnings: [], atomic: true, rebuild: false, destructive: false, empty: false, planHash: hash });

const table: ImportTarget = { kind: 'table', connectionId: 7, database: 'shop', schema: null, table: 'people' };

async function settle(ms = 1_500): Promise<void> {
    await vi.advanceTimersByTimeAsync(ms);
    await flushPromises();
}

async function open(target: ImportTarget, worker: 'online' | 'offline' = 'online') {
    api.list.mockResolvedValue({ data: [], worker: { status: worker, extensions: ['zip'] } });
    await useImportsStore().refresh();
    const wrapper = mount(ImportWizard, { props: { target }, attachTo: document.body });
    await flushPromises();

    return wizard(wrapper);
}

function wizard(wrapper: VueWrapper) {
    const field = (name: string) => wrapper.find(`[data-field="${name}"]`);

    return {
        wrapper,
        field,
        testId: (id: string) => wrapper.find(`[data-testid="${id}"]`),
        row: (name: string) => wrapper.find(`[data-row="${name}"]`),
        choose: async (name: string) => {
            const input = field('file');
            Object.defineProperty(input.element, 'files', { value: [new File(['id\n1\n'], name)], configurable: true });
            await input.trigger('change');
        },
        next: async () => {
            await wrapper.find('form').trigger('submit');
            await settle();
        },
        nextDisabled: () => wrapper.find('[data-testid="next"]').attributes('disabled') !== undefined,
        problem: () => wrapper.find('[data-testid="problem"]').text(),
    };
}

describe('ImportWizard', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        vi.useFakeTimers();
        document.body.innerHTML = '';
        api.create.mockResolvedValue(item({ receivedBytes: 0 }));
        api.append.mockResolvedValue(item());
        api.inspect.mockResolvedValue(item({ status: 'inspecting' }));
        api.get.mockResolvedValue(ready(people));
        api.cancel.mockResolvedValue(item({ status: 'cancelled' }));
        api.start.mockResolvedValue(item({ status: 'queued' }));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('suggests the format from the file name, uploads, and shows what the worker read', async () => {
        const { choose, field, next, testId } = await open(table);

        await choose('people.json');
        expect((field('format').element as HTMLSelectElement).value).toBe('json');
        await choose('people.csv');
        expect((field('format').element as HTMLSelectElement).value).toBe('csv');
        await next();

        expect(api.create).toHaveBeenCalledWith(7, { name: 'people.csv', size: 5, format: 'csv', target: { database: 'shop', schema: null, table: 'people' } });
        expect(api.inspect).toHaveBeenCalledWith('i1', { delimiter: ',', header: true, encoding: 'utf-8', nullText: '', undoFormulaProtection: false });
        expect(testId('preview').text()).toContain('Full Name');
        expect(testId('preview').text()).toContain('José');
    });

    it('reads the file again when an option changes; an error is shown and can be corrected', async () => {
        const { choose, field, next, testId, nextDisabled } = await open(table);
        await choose('people.csv');
        await next();

        api.get.mockResolvedValue(ready({ ...people, fields: [], rows: [], table: null, error: { code: 'invalid_format', message: 'Line 2 has 3 fields, the header 1.' } }));
        await field('delimiter').setValue(';');
        await settle();

        expect(api.inspect).toHaveBeenLastCalledWith('i1', expect.objectContaining({ delimiter: ';' }));
        expect(testId('inspection-error').text()).toContain('Line 2 has 3 fields');
        expect(nextDisabled()).toBe(true);

        api.get.mockResolvedValue(ready(people));
        await field('delimiter').setValue(',');
        await settle();

        expect(testId('inspection-error').exists()).toBe(false);
        expect(nextDisabled()).toBe(false);
    });

    it('does not let a late answer replace a newer one', async () => {
        const { choose, field, next, testId } = await open(table);
        await choose('people.csv');
        await next();

        let answerOld: (value: DataImportDetail) => void = () => undefined;
        api.get
            .mockImplementationOnce(() => new Promise((resolve) => (answerOld = resolve)))
            .mockResolvedValueOnce(ready({ ...people, rows: [['Newest', '2']] }));
        await field('delimiter').setValue(';');
        await field('delimiter').setValue('|');
        await settle();
        answerOld(ready({ ...people, rows: [['Oldest', '1']] }));
        await flushPromises();

        expect(testId('preview').text()).toContain('Newest');
        expect(testId('preview').text()).not.toContain('Oldest');
    });

    it('matches fields to columns, can skip one, and names the required columns left out', async () => {
        const { choose, next, row, problem, nextDisabled, testId } = await open(table);
        await choose('people.csv');
        await next();
        await next();

        const chosen = (name: string) => (row(name).find('select').element as HTMLSelectElement).value;
        expect([chosen('Full Name'), chosen('id')]).toEqual(['full_name', 'id']);
        expect(row('id').find('option[value="total"]').attributes('disabled')).toBeDefined();

        await row('id').find('select').setValue('');
        await row('id').find('select').findAll('option')[0]!.setValue();

        expect(testId('missing').text()).toContain('id');
        expect(problem()).toContain('These columns need a value and have no default: id.');
        expect(nextDisabled()).toBe(true);
    });

    it('offers duplicates only for a fully mapped key, with the MySQL note, the rollback tick and the bad row limit', async () => {
        useConnectionsStore().items = [{ id: 7, name: 'Local', type: 'mysql' }] as never;
        api.get.mockResolvedValue(ready({ ...people, table: { ...people.table!, transactional: false } }));
        const { choose, next, testId, wrapper, field, row, nextDisabled } = await open(table);
        await choose('people.csv');
        await next();
        await next();
        await next();

        await wrapper.find('[data-duplicates="update"]').setValue();
        expect(testId('mysql-note').exists()).toBe(true);
        expect(field('maxBadRows').exists()).toBe(false);
        await wrapper.find('[data-bad-rows="skip"]').setValue();
        await field('maxBadRows').setValue(25);
        expect(testId('no-rollback').exists()).toBe(true);
        expect(nextDisabled()).toBe(true);
        await field('acceptNoRollback').setValue(true);
        await next();

        expect(api.start).toHaveBeenCalledWith('i1', {
            mappings: [
                { field: 'Full Name', column: 'full_name' },
                { field: 'id', column: 'id' },
            ],
            newTable: null,
            duplicates: 'update',
            key: ['id'],
            badRows: 'skip',
            maxBadRows: 25,
            dateOrder: 'iso',
            acceptNoRollback: true,
        });
        expect(wrapper.emitted('close')).toHaveLength(1);

        expect(row('id').exists()).toBe(false);
    });

    it('offers only reporting when no key has a field for each of its columns', async () => {
        api.get.mockResolvedValue(ready({ ...people, table: { ...people.table!, keys: [['id', 'full_name']] } }));
        const { choose, next, row, testId, wrapper } = await open(table);
        await choose('people.csv');
        await next();
        await next();
        await row('Full Name').find('select').findAll('option')[0]!.setValue();
        await next();

        expect(testId('no-key').exists()).toBe(true);
        expect(wrapper.find('[data-duplicates="update"]').exists()).toBe(false);
        await next();
        expect(api.start.mock.calls[0]![1]).toMatchObject({ mappings: [{ field: 'id', column: 'id' }], duplicates: 'report', key: null });
    });

    it('a new table: changing a type asks for the SQL again, and Start waits for it', async () => {
        schema.preview.mockResolvedValueOnce(plan('first')).mockResolvedValueOnce(plan('second'));
        api.get.mockResolvedValue(
            ready({
                ...people,
                table: null,
                fields: [
                    { name: 'id', type: 'integer', maxLength: 1, nullable: false, suggestedType: 'BIGINT' },
                    { name: 'name', type: 'text', maxLength: 4, nullable: true, suggestedType: 'TEXT' },
                ],
            }),
        );
        const { choose, next, row, testId, nextDisabled, field } = await open({ kind: 'new-table', connectionId: 7, database: 'shop', schema: null });
        await choose('people.csv');
        await next();
        await next();

        expect(testId('ddl').text()).toContain('first');
        expect((field('tableName').element as HTMLInputElement).value).toBe('people');
        await row('id').find('[data-field="primaryKey"]').setValue(true);
        await row('name').find('[data-field="type"]').setValue('VARCHAR(100)');
        await flushPromises();

        expect(testId('ddl-waiting').exists()).toBe(true);
        expect(nextDisabled()).toBe(true);
        await settle(400);

        expect(schema.preview).toHaveBeenCalledTimes(2);
        const sent = schema.preview.mock.calls[1]![1];
        expect(sent.table).toBeNull();
        expect(sent.definition.primaryKey).toEqual(['id']);
        expect(sent.definition.columns.map((entry) => [entry.name, entry.type, entry.nullable])).toEqual([
            ['id', 'BIGINT', false],
            ['name', 'VARCHAR(100)', true],
        ]);
        expect(testId('ddl').text()).toContain('second');

        await next();
        expect(testId('no-key').exists()).toBe(false);
        await next();

        expect(api.start.mock.calls[0]![1]).toMatchObject({ newTable: { planHash: 'second', definition: { name: 'people' } }, duplicates: 'report', key: null });
    });

    it('an SQL file: the file, then one page with the warnings, then Run', async () => {
        api.get.mockResolvedValue(ready({ fields: [], rows: [], sheets: [], table: null, badRows: [], statements: [{ line: 1, text: 'CREATE TABLE a (b INT)' }], error: null }, { format: 'sql' }));
        const { choose, next, testId, wrapper, field } = await open({ kind: 'sql', connectionId: 7, database: 'shop', schema: null });

        expect(field('format').exists()).toBe(false);
        await choose('dump.sql');
        await next();

        expect(api.create.mock.calls[0]![1]).toMatchObject({ format: 'sql', target: { table: null } });
        expect(api.inspect).toHaveBeenCalledWith('i1', {});
        expect(testId('sql-warnings').text()).toContain('stops at the first statement that fails');
        expect(testId('sql-page').text()).toContain('CREATE TABLE a (b INT)');
        await next();

        expect(api.start).toHaveBeenCalledWith('i1', {});
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('says there is no worker already at the preview', async () => {
        api.get.mockResolvedValue(ready(null, { status: 'inspecting' }));
        const { choose, next, testId } = await open(table, 'offline');
        await choose('people.csv');

        expect(testId('no-worker').exists()).toBe(true);
        await next();
        expect(testId('no-worker').exists()).toBe(true);
        expect(testId('reading').exists()).toBe(true);
    });

    it('closing before Start deletes the uploaded file', async () => {
        const { choose, next, wrapper } = await open(table);
        await choose('people.csv');
        await next();

        await wrapper.findAll('button').find((button) => button.text() === 'Cancel')!.trigger('click');
        await flushPromises();

        expect(api.cancel).toHaveBeenCalledWith('i1');
        expect(wrapper.emitted('close')).toHaveLength(1);
    });
});
