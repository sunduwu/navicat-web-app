import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import TableDesigner from '@/components/designer/TableDesigner.vue';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useWorkspaceStore } from '@/stores/workspace';
import type { SchemaEditorInfo, SchemaPlan, TableDefinition } from '@/types/schema';

vi.mock('@/services/schema', () => ({
    schemaApi: { definition: vi.fn(), editorInfo: vi.fn(), preview: vi.fn(), apply: vi.fn(), previewAction: vi.fn(), action: vi.fn() },
}));

const api = vi.mocked(schemaApi);

const info: SchemaEditorInfo = {
    types: ['int', 'varchar(255)'],
    defaultExpressions: ['CURRENT_TIMESTAMP'],
    referentialActions: ['NO ACTION', 'CASCADE'],
    indexMethods: [],
    supportsColumnOrder: true,
    supportsAutoIncrement: true,
    tableOptions: ['comment'],
};

function definition(): TableDefinition {
    const column = (name: string, type: string) => ({
        name,
        originalName: name,
        type,
        nullable: false,
        default: { kind: 'none' as const, value: null },
        autoIncrement: name === 'id',
        comment: null,
        charset: null,
        collation: null,
        onUpdate: null,
        generationExpression: null,
        lockReason: null,
    });

    return {
        name: 'orders',
        columns: [column('id', 'int'), column('note', 'varchar(50)')],
        primaryKey: ['id'],
        primaryKeyName: null,
        indexes: [],
        foreignKeys: [],
        options: { comment: null, engine: null, charset: null, collation: null },
        checkConstraints: [],
        originalSql: null,
    };
}

function plan(extra: Partial<SchemaPlan> = {}): SchemaPlan {
    return {
        statements: ['ALTER TABLE `orders` ADD COLUMN `column1` int NULL'],
        warnings: [],
        atomic: true,
        rebuild: false,
        destructive: false,
        empty: false,
        planHash: 'a'.repeat(64),
        ...extra,
    };
}

function mountDesigner() {
    return mount(TableDesigner, {
        props: {
            tabId: 'structure:orders',
            connectionId: 7,
            location: { database: 'shop', schema: null, table: 'orders' },
            definition: definition(),
            version: 'v'.repeat(64),
            info,
        },
        attachTo: document.body,
    });
}

describe('TableDesigner', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    it('save previews then applies with the plan hash', async () => {
        api.preview.mockResolvedValue(plan());
        api.apply.mockResolvedValue({ applied: plan().statements, timeMs: 3, definition: definition(), version: 'w'.repeat(64) });
        const wrapper = mountDesigner();

        await wrapper.find('[data-testid="add-column"]').trigger('click');
        await wrapper.find('[data-testid="designer-save"]').trigger('click');
        await flushPromises();

        expect(api.preview).toHaveBeenCalledWith(7, expect.objectContaining({ database: 'shop', schema: null, table: 'orders', baseVersion: 'v'.repeat(64) }));
        const desired = api.preview.mock.calls[0]?.[1].definition;
        expect(desired?.columns.map((c) => c.name)).toEqual(['id', 'note', 'column1']);
        expect(wrapper.find('[data-testid="review-statements"]').text()).toContain('ADD COLUMN `column1`');
        expect(api.apply).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        expect(api.apply).toHaveBeenCalledWith(7, expect.objectContaining({ planHash: 'a'.repeat(64), baseVersion: 'v'.repeat(64) }));
        expect(wrapper.emitted('saved')?.[0]).toEqual([{ database: 'shop', schema: null, table: 'orders' }]);
        expect(wrapper.find('[data-testid="review-dialog"]').exists()).toBe(false);
    });

    it('destructive warnings require acknowledgement before apply', async () => {
        api.preview.mockResolvedValue(
            plan({ destructive: true, warnings: [{ code: 'drop_column', message: 'Column “note” and its data will be dropped.', destructive: true }] }),
        );
        api.apply.mockResolvedValue({ applied: [], timeMs: 1, definition: definition(), version: 'w'.repeat(64) });
        const wrapper = mountDesigner();

        await wrapper.findAll('[data-testid="remove-column"]')[1]?.trigger('click');
        await wrapper.find('[data-testid="designer-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="review-dialog"]').text()).toContain('and its data will be dropped');
        const confirm = wrapper.find('[data-testid="confirm-apply"]');
        expect(confirm.attributes('disabled')).toBeDefined();
        await confirm.trigger('click');
        expect(api.apply).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="review-ack"]').setValue(true);
        expect(wrapper.find('[data-testid="confirm-apply"]').attributes('disabled')).toBeUndefined();
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();
        expect(api.apply).toHaveBeenCalledTimes(1);
    });

    it('stale 409 shows reload banner and keeps edits', async () => {
        api.preview.mockRejectedValue(new ApiError('The table was changed since you opened it.', 'schema_stale', 409));
        const wrapper = mountDesigner();

        await wrapper.find('[data-testid="add-column"]').trigger('click');
        await wrapper.find('[data-testid="designer-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="stale-banner"]').text()).toContain('changed since you opened it');
        expect(wrapper.findAll('[data-testid="column-name"]')).toHaveLength(3);

        await wrapper.find('[data-testid="stale-reload"]').trigger('click');
        expect(wrapper.emitted('reload')).toHaveLength(1);
    });

    it('failure lists applied statements and failed index', async () => {
        api.preview.mockResolvedValue(plan({ atomic: false, statements: ['ALTER a', 'ALTER b'] }));
        api.apply.mockRejectedValue(
            new ApiError('Duplicate column name', 'query_failed', 422, {}, { details: { applied: ['ALTER a'], failedIndex: 1 } }),
        );
        const wrapper = mountDesigner();

        await wrapper.find('[data-testid="add-column"]').trigger('click');
        await wrapper.find('[data-testid="designer-save"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-testid="review-dialog"]').text()).toContain('cannot be rolled back');
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        const failure = wrapper.find('[data-testid="apply-failure"]');
        expect(failure.text()).toContain('Statement 2 of 2 failed');
        expect(failure.text()).toContain('Duplicate column name');
        expect(failure.text()).toContain('ALTER a');
        expect(wrapper.emitted('reload')).toHaveLength(1);
    });

    it('close guard is registered while dirty', async () => {
        const workspace = useWorkspaceStore();
        const guard = vi.spyOn(workspace, 'setCloseGuard');
        const wrapper = mountDesigner();
        const registered = guard.mock.calls.find(([id, fn]) => id === 'structure:orders' && fn !== null)?.[1];

        expect(registered).toBeTypeOf('function');
        expect(registered?.()).toBeNull();

        await wrapper.findAll('[data-testid="column-name"]')[1]?.setValue('remark');
        expect(registered?.()).toContain('unsaved');

        await wrapper.find('[data-testid="designer-revert"]').trigger('click');
        expect(registered?.()).toBeNull();
        expect((wrapper.findAll('[data-testid="column-name"]')[1]?.element as HTMLInputElement).value).toBe('note');

        wrapper.unmount();
        expect(guard).toHaveBeenLastCalledWith('structure:orders', null);
    });

    it('problems block the preview', async () => {
        const wrapper = mountDesigner();

        await wrapper.findAll('[data-testid="column-name"]')[1]?.setValue('ID');
        await wrapper.find('[data-testid="designer-save"]').trigger('click');
        await flushPromises();

        expect(api.preview).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="designer-problems"]').text()).toContain('Column “ID” appears more than once.');
    });
});
