import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RolesTab from '@/components/workspace/tabs/RolesTab.vue';
import { adminApi } from '@/services/admin';
import type { RoleMatrix } from '@/types/admin';
import type { WorkspaceTab } from '@/types/workspace';

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: { auth: { permissions: ['users.manage'] } } }) }));
vi.mock('@/services/admin', () => ({ adminApi: { roles: vi.fn(), saveRole: vi.fn() } }));

const api = vi.mocked(adminApi);
const tab: WorkspaceTab = { id: 'roles:roles', kind: 'roles', title: 'Roles & Permissions', params: {} };

function matrix(canEdit: boolean): RoleMatrix {
    return {
        roles: [
            { value: 'super_admin', label: 'Super Administrator', editable: false },
            { value: 'developer', label: 'Developer', editable: true },
        ],
        permissions: [
            { value: 'structure.view', label: 'View database structures' },
            { value: 'data.import', label: 'Import data' },
        ],
        matrix: { super_admin: ['structure.view', 'data.import'], developer: ['structure.view'] },
        canEdit,
    };
}

const box = (wrapper: ReturnType<typeof mount>, role: string, permission: string) => wrapper.find(`[data-cell="${role}:${permission}"] input`);

describe('RolesTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('shows the grid read-only to everyone but the Super Administrator', async () => {
        api.roles.mockResolvedValue(matrix(false));
        const wrapper = mount(RolesTab, { props: { tab } });
        await flushPromises();

        expect((box(wrapper, 'developer', 'structure.view').element as HTMLInputElement).checked).toBe(true);
        expect(box(wrapper, 'developer', 'data.import').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-testid="save-roles"]').exists()).toBe(false);
    });

    it('locks the Super Administrator and saves after confirming the changes', async () => {
        api.roles.mockResolvedValue(matrix(true));
        api.saveRole.mockResolvedValue({ added: ['data.import'], removed: [], matrix: { super_admin: ['structure.view', 'data.import'], developer: ['structure.view', 'data.import'] } });
        const wrapper = mount(RolesTab, { props: { tab } });
        await flushPromises();

        expect(box(wrapper, 'super_admin', 'data.import').attributes('disabled')).toBeDefined();
        expect((box(wrapper, 'super_admin', 'data.import').element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.find('[data-testid="save-roles"]').attributes('disabled')).toBeDefined();

        await box(wrapper, 'developer', 'data.import').setValue(true);
        await wrapper.find('[data-testid="save-roles"]').trigger('click');
        expect(api.saveRole).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="roles-confirm"]').text()).toContain('Developer');
        expect(wrapper.find('[data-testid="roles-confirm"]').text()).toContain('+ Import data');

        await wrapper.find('[data-testid="confirm-save-roles"]').trigger('click');
        await flushPromises();
        expect(api.saveRole).toHaveBeenCalledWith('developer', ['structure.view', 'data.import']);
        expect(wrapper.find('[data-testid="save-roles"]').attributes('disabled')).toBeDefined();
    });
});
