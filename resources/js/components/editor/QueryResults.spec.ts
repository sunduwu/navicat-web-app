import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import QueryResults from '@/components/editor/QueryResults.vue';
import { useConnectionsStore } from '@/stores/connections';
import { useExportsStore } from '@/stores/exports';
import type { ConnectionProfile } from '@/types';
import type { QueryRun, StatementResult } from '@/types/query';

const permissions = { value: ['sql.execute', 'data.export'] };

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { permissions: permissions.value } } }),
}));

vi.mock('@/services/exports', () => ({
    exportsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: ['zip'] } })), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

// The grid (AG Grid) is not under test here.
vi.mock('@/components/editor/ResultGrid.vue', () => ({
    __esModule: true,
    default: { name: 'ResultGrid', props: ['columns', 'rows'], template: '<div data-testid="grid" />' },
}));

function statement(overrides: Partial<StatementResult>): StatementResult {
    return {
        index: 0,
        sql: 'SELECT 1',
        range: { startLine: 1, startColumn: 1, endLine: 1, endColumn: 9 },
        status: 'succeeded',
        timeMs: 1.2,
        hasResultSet: false,
        columns: [],
        rows: [],
        rowCount: 0,
        truncated: false,
        rowsOmitted: false,
        affectedRows: null,
        messages: [],
        moreResults: [],
        error: null,
        ...overrides,
    };
}

function run(statements: StatementResult[], overrides: Partial<QueryRun> = {}): QueryRun {
    return {
        runId: 'r',
        database: 'shop',
        readOnly: false,
        cancelled: false,
        transactionRolledBack: false,
        statementCount: statements.length,
        notRun: 0,
        totalTimeMs: 5,
        statements,
        ...overrides,
    };
}

const props = { requestError: null, running: false, elapsedMs: 0, exportName: 'Query 1', script: null };

describe('QueryResults', () => {
    beforeEach(() => setActivePinia(createPinia()));

    it('shows the first result set after a successful run', async () => {
        const wrapper = mount(QueryResults, { props: { ...props, run: null } });

        await wrapper.setProps({
            run: run([
                statement({ index: 0, sql: 'UPDATE t SET a = 1', affectedRows: 3 }),
                statement({ index: 1, hasResultSet: true, columns: [{ name: 'a', type: 'int' }], rows: [[1]], rowCount: 1 }),
            ]),
        });
        await vi.dynamicImportSettled();

        expect(wrapper.find('[data-result="1"]').attributes('aria-selected')).toBe('true');
        expect(wrapper.find('[data-testid="export-csv"]').exists()).toBe(true);
    });

    it('shows every result set of a batch as its own tab', async () => {
        const wrapper = mount(QueryResults, { props: { ...props, run: null } });
        const part = { columns: [{ name: 'b', type: 'int' }], rows: [[2], [3]], rowCount: 2, truncated: false, rowsOmitted: false };

        await wrapper.setProps({
            run: run([
                statement({
                    index: 0,
                    hasResultSet: true,
                    columns: [{ name: 'a', type: 'int' }],
                    rows: [[1]],
                    rowCount: 1,
                    moreResults: [part, { ...part, rows: [], rowCount: 0, rowsOmitted: true }],
                }),
            ]),
        });
        await vi.dynamicImportSettled();

        const tabs = wrapper.findAll('[role="tab"][data-result]').map((tab) => tab.attributes('data-result'));
        expect(tabs).toEqual(['0', '0.1', '0.2', 'messages']);
        expect(wrapper.find('[data-result="0"]').attributes('aria-selected')).toBe('true');

        await wrapper.find('[data-result="0.1"]').trigger('click');
        expect(wrapper.findComponent({ name: 'ResultGrid' }).props('rows')).toEqual([[2], [3]]);
        expect(wrapper.find('[data-result="0.1"]').text()).toContain('2');

        await wrapper.find('[data-result="0.2"]').trigger('click');
        expect(wrapper.findComponent({ name: 'ResultGrid' }).exists()).toBe(false);
        expect(wrapper.text()).toContain('This result was not sent');
    });

    it('shows the messages, with the error, when a statement failed', async () => {
        const wrapper = mount(QueryResults, { props: { ...props, run: null } });

        await wrapper.setProps({
            run: run(
                [
                    statement({ index: 0, hasResultSet: true, rowCount: 0 }),
                    statement({
                        index: 1,
                        sql: 'SELECT * FORM t',
                        status: 'failed',
                        error: { code: 'query_failed', message: "syntax error near 'FORM t'", sqlState: '42000', engineCode: '1064' },
                    }),
                ],
                { notRun: 2, transactionRolledBack: true },
            ),
        });

        const messages = wrapper.find('[data-testid="query-messages"]');
        expect(wrapper.find('[data-result="messages"]').attributes('aria-selected')).toBe('true');
        expect(messages.find('[data-status="failed"]').text().replace(/\s+/g, ' ')).toContain("syntax error near 'FORM t' (SQLSTATE 42000)");
        expect(messages.text()).toContain('2 statements not run');
        expect(messages.text()).toContain('rolled back');
    });

    it('emits reveal when a statement is clicked', async () => {
        const failed = statement({ index: 0, status: 'failed', error: { code: 'x', message: 'bad', sqlState: null, engineCode: null } });
        const wrapper = mount(QueryResults, { props: { ...props, run: null } });

        await wrapper.setProps({ run: run([failed]) });
        await wrapper.find('[data-status="failed"]').trigger('click');

        expect(wrapper.emitted('reveal')?.[0]).toEqual([failed]);
    });

    it('hides export without the data.export permission', async () => {
        permissions.value = ['sql.execute'];
        const wrapper = mount(QueryResults, { props: { ...props, run: null } });

        await wrapper.setProps({ run: run([statement({ hasResultSet: true, columns: [{ name: 'a', type: null }], rows: [[1]], rowCount: 1 })]) });

        expect(wrapper.find('[data-testid="export-csv"]').exists()).toBe(false);
        permissions.value = ['sql.execute', 'data.export'];
    });

    it("hides export when the connection's own permissions lack data.export (a read share without it)", async () => {
        useConnectionsStore().hydrate([{ id: 4, name: 'Shared', type: 'mysql', access: 'read', permissions: ['structure.view', 'sql.execute'] } as unknown as ConnectionProfile]);
        const wrapper = mount(QueryResults, { props: { ...props, run: null, connectionId: 4 } });

        await wrapper.setProps({ run: run([statement({ hasResultSet: true, columns: [{ name: 'a', type: null }], rows: [[1]], rowCount: 1 })]) });

        expect(wrapper.find('[data-testid="export-csv"]').exists()).toBe(false);
    });

    it('shows a request failure', () => {
        const wrapper = mount(QueryResults, { props: { ...props, run: null, requestError: { code: 'unknown_database', message: 'Database "x" does not exist.' } } });

        expect(wrapper.find('[role="alert"]').text()).toContain('Database "x" does not exist.');
    });

    it('exports the full result of the whole statement, cut from the script that ran', async () => {
        const long = `SELECT ${'1 + '.repeat(1000)}1 AS n`;
        const script = { connectionId: 7, database: null, sql: `SELECT 0;\n${long};\nSELECT 2` };
        const wrapper = mount(QueryResults, { props: { ...props, run: null, script } });

        await wrapper.setProps({
            run: run([
                statement({
                    index: 1,
                    // The API sends only the first 2,000 characters.
                    sql: long.slice(0, 2000),
                    range: { startLine: 2, startColumn: 1, endLine: 2, endColumn: long.length + 1 },
                    hasResultSet: true,
                    rowsOmitted: true,
                }),
            ]),
        });
        await wrapper.find('[data-testid="export-full"]').trigger('click');

        expect(useExportsStore().dialog).toEqual({ kind: 'query', connectionId: 7, database: 'shop', sql: long, name: 'Query 1' });
    });

    it('has no full export without the script, or without the permission', async () => {
        const result = run([statement({ hasResultSet: true, columns: [{ name: 'a', type: null }], rows: [[1]], rowCount: 1 })]);
        const without = mount(QueryResults, { props: { ...props, run: null } });
        await without.setProps({ run: result });
        expect(without.find('[data-testid="export-full"]').exists()).toBe(false);

        permissions.value = ['sql.execute'];
        const denied = mount(QueryResults, { props: { ...props, run: null, script: { connectionId: 7, database: null, sql: 'SELECT 1' } } });
        await denied.setProps({ run: result });
        expect(denied.find('[data-testid="export-full"]').exists()).toBe(false);
        permissions.value = ['sql.execute', 'data.export'];
    });

    it('oracle wording for a rolled-back run', () => {
        const done = run([statement({ sql: "UPDATE t SET a = 1", affectedRows: 1 })], { transactionRolledBack: true });
        const oracle = mount(QueryResults, { props: { ...props, run: done, engine: 'oracle' } });
        const other = mount(QueryResults, { props: { ...props, run: done, engine: 'pgsql' } });

        expect(oracle.find('[data-testid="rolled-back"]').text()).toBe('Changes not committed in this run were rolled back: add COMMIT to keep them.');
        expect(other.find('[data-testid="rolled-back"]').text()).toBe('A transaction left open by the script was rolled back');
    });

    it("shows the note that Oracle's DDL committed earlier changes", () => {
        const note = 'Oracle committed the earlier changes when it ran the DDL statement.';
        const wrapper = mount(QueryResults, { props: { ...props, run: run([statement({ sql: 'CREATE TABLE t (a NUMBER)', messages: [note] })]), engine: 'oracle' } });

        expect(wrapper.find('[data-testid="query-messages"]').text()).toContain(note);
    });
});

