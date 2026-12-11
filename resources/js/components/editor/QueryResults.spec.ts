import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import QueryResults from '@/components/editor/QueryResults.vue';
import type { QueryRun, StatementResult } from '@/types/query';

const permissions = { value: ['sql.execute', 'data.export'] };

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { permissions: permissions.value } } }),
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

const props = { requestError: null, running: false, elapsedMs: 0, exportName: 'Query 1' };

describe('QueryResults', () => {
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

    it('shows a request failure', () => {
        const wrapper = mount(QueryResults, { props: { ...props, run: null, requestError: { code: 'unknown_database', message: 'Database "x" does not exist.' } } });

        expect(wrapper.find('[role="alert"]').text()).toContain('Database "x" does not exist.');
    });
});
