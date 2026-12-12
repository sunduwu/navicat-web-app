import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ObjectEditor from '@/components/objects/ObjectEditor.vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ObjectEditorInfo, ObjectLocation, ObjectPlan } from '@/types/objects';

const fake = vi.hoisted(() => {
    const editor = {
        value: '',
        options: {} as Record<string, unknown>,
        listeners: [] as (() => void)[],
        getValue(): string {
            return editor.value;
        },
        setValue(value: string): void {
            editor.value = value;
            editor.listeners.forEach((listener) => listener());
        },
        onDidChangeModelContent(listener: () => void) {
            editor.listeners.push(listener);

            return { dispose: () => undefined };
        },
        updateOptions(options: Record<string, unknown>): void {
            Object.assign(editor.options, options);
        },
        addCommand: () => null,
        focus: () => undefined,
        dispose: () => undefined,
    };

    return { editor };
});

vi.mock('@/editor/useMonaco', () => ({
    LIGHT_THEME: 'light',
    DARK_THEME: 'dark',
    loadMonaco: () =>
        Promise.resolve({
            editor: {
                create: (_host: HTMLElement, options: { value: string } & Record<string, unknown>) => {
                    fake.editor.value = options.value;
                    fake.editor.listeners = [];
                    fake.editor.options = { ...options };

                    return fake.editor;
                },
                setTheme: () => undefined,
            },
            KeyMod: { CtrlCmd: 2048 },
            KeyCode: { KeyS: 49 },
        }),
}));

vi.mock('@/services/objects', () => ({
    objectApi: { definition: vi.fn(), preview: vi.fn(), apply: vi.fn(), action: vi.fn(), maintenance: vi.fn(), run: vi.fn() },
}));

const api = vi.mocked(objectApi);

const info: ObjectEditorInfo = { kinds: ['view', 'procedure', 'function', 'trigger'], rename: ['view'], triggerToggle: false, maintenance: ['analyze'], definerClause: true };
const view: ObjectLocation = { connectionId: 7, database: 'shop', schema: null, kind: 'view', name: 'v', table: null, lookupName: 'v' };
const original = 'CREATE VIEW v AS SELECT 1';
const version = 'v'.repeat(64);

function plan(extra: Partial<ObjectPlan> = {}): ObjectPlan {
    return {
        statements: ['DROP VIEW v', 'CREATE VIEW v AS SELECT 2'],
        warnings: [],
        atomic: true,
        path: 'drop_create',
        restore: [],
        dropOldOverload: null,
        destructive: false,
        planHash: 'a'.repeat(64),
        ...extra,
    };
}

function mountEditor(props: Partial<InstanceType<typeof ObjectEditor>['$props']> = {}) {
    return mount(ObjectEditor, {
        props: {
            tabId: 'definition:v',
            location: view,
            engine: 'mysql',
            canModify: true,
            canExecute: true,
            definition: original,
            version,
            info,
            parameters: null,
            ...props,
        },
        attachTo: document.body,
    });
}

/** Types into the editor and lets the toolbar re-render. */
async function type(text: string): Promise<void> {
    fake.editor.setValue(text);
    await flushPromises();
}

async function ready(props: Partial<InstanceType<typeof ObjectEditor>['$props']> = {}) {
    const wrapper = mountEditor(props);
    await flushPromises();

    return wrapper;
}

describe('ObjectEditor', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    it('save previews then applies with the plan hash', async () => {
        api.preview.mockResolvedValue(plan());
        api.apply.mockResolvedValue({
            result: { status: 'succeeded', applied: plan().statements, timeMs: 4 },
            object: { database: 'shop', schema: null, kind: 'view', name: 'v', table: null, lookupName: null },
            definition: 'CREATE VIEW v AS SELECT 2',
            version: 'w'.repeat(64),
        });
        const wrapper = await ready();

        await type('CREATE VIEW v AS SELECT 2');
        await wrapper.find('[data-testid="object-save"]').trigger('click');
        await flushPromises();

        expect(api.preview).toHaveBeenCalledWith(view, 'CREATE VIEW v AS SELECT 2', version);
        expect(wrapper.find('[data-testid="review-statements"]').text()).toContain('DROP VIEW v;');
        expect(api.apply).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        expect(api.apply).toHaveBeenCalledWith(view, 'CREATE VIEW v AS SELECT 2', version, 'a'.repeat(64));
        expect(wrapper.emitted('saved')?.[0]).toEqual([{ ...view, lookupName: 'v' }]);
        expect(wrapper.find('[data-testid="review-dialog"]').exists()).toBe(false);
    });

    it('a new object says Create and sends no base version', async () => {
        api.preview.mockResolvedValue(plan({ statements: ['CREATE VIEW w AS SELECT 1'], path: 'create' }));
        const wrapper = await ready({ location: { ...view, name: null, lookupName: null }, definition: 'CREATE VIEW w AS SELECT 1', version: null });

        expect(wrapper.find('[data-testid="object-save"]').text()).toContain('Create');
        await wrapper.find('[data-testid="object-save"]').trigger('click');
        await flushPromises();

        expect(api.preview).toHaveBeenCalledWith({ ...view, name: null, lookupName: null }, 'CREATE VIEW w AS SELECT 1', null);
    });

    it('preview shows restore and old-overload statements as conditional', async () => {
        api.preview.mockResolvedValue(plan({ restore: ['CREATE VIEW v AS SELECT 1'], dropOldOverload: 'DROP FUNCTION f(integer)', atomic: false }));
        const wrapper = await ready();

        await wrapper.find('[data-testid="object-preview"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="review-restore"]').text()).toContain('Only if a statement fails');
        expect(wrapper.find('[data-testid="review-restore"]').text()).toContain('CREATE VIEW v AS SELECT 1');
        expect(wrapper.find('[data-testid="review-overload"]').text()).toContain('DROP FUNCTION f(integer)');
        expect(wrapper.find('[data-testid="confirm-apply"]').exists()).toBe(false);
    });

    it('stale 409 keeps the text and shows the banner', async () => {
        api.preview.mockRejectedValue(new ApiError('The object was changed since you opened it.', 'schema_stale', 409));
        const wrapper = await ready();

        await type('CREATE VIEW v AS SELECT 3');
        await wrapper.find('[data-testid="object-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="object-stale"]').text()).toContain('changed since you opened it');
        expect(fake.editor.getValue()).toBe('CREATE VIEW v AS SELECT 3');

        await wrapper.find('[data-testid="object-stale-reload"]').trigger('click');
        expect(wrapper.emitted('reload')).toHaveLength(1);
    });

    it.each([
        [true, 'The original was restored.'],
        [false, 'Restoring the original failed'],
    ])('a failed save says whether the original came back (restored: %s)', async (restored, text) => {
        api.preview.mockResolvedValue(plan({ statements: ['CREATE tmp', 'DROP tmp', 'DROP v', 'CREATE v'], atomic: false }));
        api.apply.mockRejectedValue(
            new ApiError('Unknown column x', 'query_failed', 422, {}, { details: { status: 'failed', applied: ['CREATE tmp', 'DROP tmp', 'DROP v'], failedIndex: 3, restored } }),
        );
        const wrapper = await ready();

        await type('CREATE VIEW v AS SELECT x');
        await wrapper.find('[data-testid="object-save"]').trigger('click');
        await flushPromises();
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        const failure = wrapper.find('[data-testid="object-failure"]');
        expect(failure.text()).toContain('Statement 4 of 4 failed');
        expect(failure.text()).toContain('Unknown column x');
        expect(failure.text()).toContain(text);
        expect(fake.editor.getValue()).toBe('CREATE VIEW v AS SELECT x');
    });

    it('other errors show in the error banner', async () => {
        api.preview.mockRejectedValue(new ApiError('A view named “w” already exists.', 'object_exists', 422));
        const wrapper = await ready();

        await wrapper.find('[data-testid="object-preview"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="object-error"]').text()).toContain('already exists');
    });

    it('read-only users see no Save and a read-only editor', async () => {
        const wrapper = await ready({ canModify: false });

        expect(wrapper.find('[data-testid="object-save"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="object-preview"]').exists()).toBe(false);
        expect(fake.editor.options.readOnly).toBe(true);
        expect(wrapper.text()).toContain('Modify Schema');
    });

    it('revert puts the loaded definition back', async () => {
        const wrapper = await ready();

        fake.editor.setValue('CREATE VIEW v AS SELECT 9');
        await flushPromises();
        await wrapper.find('[data-testid="object-revert"]').trigger('click');

        expect(fake.editor.getValue()).toBe(original);
    });

    it('closing a dirty tab asks', async () => {
        const workspace = useWorkspaceStore();
        const guard = vi.spyOn(workspace, 'setCloseGuard');
        await ready();

        const check = guard.mock.calls[0]?.[1];
        expect(check?.()).toBeNull();
        fake.editor.setValue('CREATE VIEW v AS SELECT 2');
        expect(check?.()).toContain('unsaved changes');
    });

    it('offers Run only for routines and only with sql.execute', async () => {
        const procedure: ObjectLocation = { ...view, kind: 'procedure', name: 'p', lookupName: 'p' };

        expect((await ready()).find('[data-testid="object-run-toggle"]').exists()).toBe(false);
        expect((await ready({ location: procedure, canExecute: false })).find('[data-testid="object-run-toggle"]').exists()).toBe(false);

        const parameters = [{ position: 1, name: 'p_id', mode: 'IN' as const, type: 'int' }];
        const wrapper = await ready({ location: procedure, parameters });
        expect(wrapper.find('[data-testid="routine-run-panel"]').exists()).toBe(false);

        await wrapper.find('[data-testid="object-run-toggle"]').trigger('click');
        expect(wrapper.find('[data-testid="routine-run-panel"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="run-arg"]').exists()).toBe(true);

        await wrapper.find('[data-testid="object-run-toggle"]').trigger('click');
        expect(wrapper.find('[data-testid="routine-run-panel"]').exists()).toBe(false);
    });

    it('after a failed restore the editor creates the object again', async () => {
        api.preview.mockResolvedValue(plan({ statements: ['DROP v', 'CREATE v'], atomic: false }));
        api.apply.mockRejectedValueOnce(
            new ApiError('The connection to the database server was lost.', 'not_connected', 422, {}, {
                details: { status: 'partial', applied: ['DROP v'], failedIndex: 1, restored: false, original: 'CREATE VIEW v AS SELECT 0' },
            }),
        );
        const wrapper = await ready();
        const save = async () => {
            await wrapper.find('[data-testid="object-save"]').trigger('click');
            await flushPromises();
        };

        await type('CREATE VIEW v AS SELECT 2');
        await save();
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="object-save"]').text()).toContain('Create');
        await wrapper.find('[data-testid="object-load-original"]').trigger('click');
        expect(fake.editor.getValue()).toBe('CREATE VIEW v AS SELECT 0');

        await save();
        expect(api.preview).toHaveBeenLastCalledWith({ ...view, name: null, lookupName: null }, 'CREATE VIEW v AS SELECT 0', null);

        api.apply.mockResolvedValueOnce({
            result: { status: 'succeeded', applied: ['CREATE v'], timeMs: 1 },
            object: { database: 'shop', schema: null, kind: 'view', name: 'v', table: null, lookupName: null },
            definition: 'CREATE VIEW v AS SELECT 0',
            version: 'x'.repeat(64),
        });
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();

        expect(api.apply).toHaveBeenLastCalledWith({ ...view, name: null, lookupName: null }, 'CREATE VIEW v AS SELECT 0', null, 'a'.repeat(64));
        expect(wrapper.find('[data-testid="object-save"]').text()).toContain('Save');
    });

    it('a lost object keeps asking before the tab closes', async () => {
        api.preview.mockResolvedValue(plan());
        api.apply.mockRejectedValue(new ApiError('Lost', 'not_connected', 422, {}, { details: { status: 'partial', applied: ['DROP v'], failedIndex: 1, restored: false, original: original } }));
        const guard = vi.spyOn(useWorkspaceStore(), 'setCloseGuard');
        const wrapper = await ready();

        await type('CREATE VIEW v AS SELECT 2');
        await wrapper.find('[data-testid="object-save"]').trigger('click');
        await flushPromises();
        await wrapper.find('[data-testid="confirm-apply"]').trigger('click');
        await flushPromises();
        await type(original);

        expect(guard.mock.calls[0]?.[1]?.()).toContain('no longer exists');
    });
});
