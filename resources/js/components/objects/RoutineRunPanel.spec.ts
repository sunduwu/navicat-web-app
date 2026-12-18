import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RoutineRunPanel from '@/components/objects/RoutineRunPanel.vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import type { ObjectLocation, RoutineParameter } from '@/types/objects';
import type { QueryRun } from '@/types/query';

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: { auth: { permissions: ['sql.execute', 'data.export'] } } }) }));

// The grid (AG Grid) is not under test here.
vi.mock('@/components/editor/ResultGrid.vue', () => ({
    __esModule: true,
    default: { name: 'ResultGrid', props: ['columns', 'rows'], template: '<div data-testid="grid" />' },
}));

vi.mock('@/services/objects', () => ({
    objectApi: { definition: vi.fn(), preview: vi.fn(), apply: vi.fn(), action: vi.fn(), maintenance: vi.fn(), run: vi.fn() },
}));

const api = vi.mocked(objectApi);
const procedure: ObjectLocation = { connectionId: 7, database: 'shop', schema: null, kind: 'procedure', name: 'report', table: null, lookupName: 'report' };
const parameters: RoutineParameter[] = [
    { position: 1, name: 'p_from', mode: 'IN', type: 'date' },
    { position: 2, name: 'p_total', mode: 'OUT', type: 'int' },
    { position: 3, name: 'p_note', mode: 'INOUT', type: 'varchar(20)' },
];

function run(): QueryRun {
    return {
        runId: 'r1',
        database: 'shop',
        readOnly: false,
        cancelled: false,
        transactionRolledBack: false,
        statementCount: 2,
        notRun: 0,
        totalTimeMs: 3,
        statements: [
            {
                index: 0,
                sql: 'CALL `shop`.`report`(?, @dbs_p2, @dbs_p3)',
                range: { startLine: 1, startColumn: 1, endLine: 1, endColumn: 40 },
                status: 'succeeded',
                timeMs: 1,
                hasResultSet: true,
                columns: [{ name: 'day', type: null }],
                rows: [['2026-12-01']],
                rowCount: 1,
                truncated: false,
                rowsOmitted: false,
                affectedRows: null,
                messages: [],
                moreResults: [],
                error: null,
            },
        ],
    } as unknown as QueryRun;
}

describe('RoutineRunPanel', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('sends the IN and INOUT arguments in order, with NULLs, and shows the results', async () => {
        const result = run();
        api.run.mockResolvedValue(result);
        const wrapper = mount(RoutineRunPanel, { props: { location: procedure, parameters }, attachTo: document.body });

        const inputs = wrapper.findAll('[data-testid="run-arg"]');
        expect(inputs).toHaveLength(2);
        expect(wrapper.text()).toContain('p_from (date)');
        expect(wrapper.text()).toContain('p_total');

        await inputs[0]!.setValue('2026-12-01');
        await wrapper.findAll('[data-testid="run-arg-null"]')[1]!.setValue(true);
        expect(wrapper.findAll('[data-testid="run-arg"]')[1]!.attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="run-submit"]').trigger('click');
        await flushPromises();

        expect(api.run).toHaveBeenCalledWith(procedure, ['2026-12-01', null]);
        expect(wrapper.findComponent({ name: 'QueryResults' }).props('run')).toEqual(result);
    });

    it('an empty field is an empty string, not NULL', async () => {
        api.run.mockResolvedValue(run());
        const wrapper = mount(RoutineRunPanel, { props: { location: procedure, parameters }, attachTo: document.body });

        await wrapper.find('[data-testid="run-submit"]').trigger('click');
        await flushPromises();

        expect(api.run).toHaveBeenCalledWith(procedure, ['', '']);
    });

    it('shows a refused run', async () => {
        api.run.mockRejectedValue(new ApiError('Enter 2 arguments.', 'invalid_statement', 422));
        const wrapper = mount(RoutineRunPanel, { props: { location: procedure, parameters }, attachTo: document.body });

        await wrapper.find('[data-testid="run-submit"]').trigger('click');
        await flushPromises();

        expect(wrapper.findComponent({ name: 'QueryResults' }).props('requestError')).toEqual({ code: 'invalid_statement', message: 'Enter 2 arguments.' });
    });

    it('says so when the parameters could not be read', () => {
        const wrapper = mount(RoutineRunPanel, { props: { location: procedure, parameters: null } });

        expect(wrapper.find('[data-testid="run-submit"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('cannot be run from here');
    });
});
