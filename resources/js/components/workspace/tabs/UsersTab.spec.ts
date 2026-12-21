import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import UsersTab from '@/components/workspace/tabs/UsersTab.vue';
import { adminApi } from '@/services/admin';
import { ApiError } from '@/services/http';
import type { AdminUser } from '@/types/admin';
import type { WorkspaceTab } from '@/types/workspace';

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: { auth: { user: { id: 1 }, permissions: ['users.manage'] } } }) }));

vi.mock('@/services/admin', () => ({
    adminApi: {
        users: vi.fn(),
        createUser: vi.fn(),
        updateUser: vi.fn(),
        deactivate: vi.fn(),
        reactivate: vi.fn(),
        resetPassword: vi.fn(),
        assignableRoles: vi.fn(),
        userConnections: vi.fn(),
        changeShare: vi.fn(),
        revokeShare: vi.fn(),
        transfer: vi.fn(),
    },
}));

const api = vi.mocked(adminApi);
const tab: WorkspaceTab = { id: 'users:users', kind: 'users', title: 'Users', params: {} };

function user(id: number, extra: Partial<AdminUser> = {}): AdminUser {
    return { id, name: `User ${id}`, email: `u${id}@example.com`, role: 'developer', roleLabel: 'Developer', active: true, lastLoginAt: null, mustChangePassword: false, ...extra };
}

async function mountTab() {
    const wrapper = mount(UsersTab, { props: { tab }, attachTo: document.body });
    await flushPromises();

    return wrapper;
}

const row = (wrapper: Awaited<ReturnType<typeof mountTab>>, id: number) => wrapper.find(`[data-user="${id}"]`);

describe('UsersTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
        api.users.mockResolvedValue([user(1, { name: 'Me', role: 'admin', roleLabel: 'Administrator' }), user(2), user(3, { active: false })]);
        api.assignableRoles.mockResolvedValue([
            { value: 'admin', label: 'Administrator' },
            { value: 'developer', label: 'Developer' },
            { value: 'read_only', label: 'Read-Only User' },
        ]);
        api.userConnections.mockResolvedValue([]);
    });

    it('lists users and searches on the server', async () => {
        const wrapper = await mountTab();

        expect(wrapper.findAll('[data-user]')).toHaveLength(3);
        expect(row(wrapper, 3).text()).toContain('Inactive');

        await wrapper.find('[data-testid="user-search"]').setValue('dana');
        await wrapper.find('[data-testid="user-search"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        expect(api.users).toHaveBeenLastCalledWith('dana');
    });

    it('creates a user with a role the server allows, and shows field errors', async () => {
        const wrapper = await mountTab();
        await wrapper.find('[data-testid="create-user"]').trigger('click');
        await flushPromises();

        const roles = wrapper.findAll('[data-testid="user-role"] option').map((option) => option.attributes('value'));
        expect(roles).toEqual(['admin', 'developer', 'read_only']);
        expect((wrapper.find('[data-testid="user-role"]').element as HTMLSelectElement).value).toBe('read_only');

        api.createUser.mockRejectedValueOnce(new ApiError('The given data was invalid.', 'validation_failed', 422, { email: ['The email has already been taken.'] }));
        await wrapper.find('[data-testid="user-name"]').setValue('Dana');
        await wrapper.find('[data-testid="user-email"]').setValue('dana@example.com');
        await wrapper.find('[data-testid="user-password"]').setValue('Temp-pass-123');
        await wrapper.find('[data-testid="user-password-confirmation"]').setValue('Temp-pass-123');
        await wrapper.find('[data-testid="user-form"]').trigger('submit');
        await flushPromises();

        expect(api.createUser).toHaveBeenCalledWith({ name: 'Dana', email: 'dana@example.com', role: 'read_only', password: 'Temp-pass-123', password_confirmation: 'Temp-pass-123' });
        expect(wrapper.text()).toContain('The email has already been taken.');

        api.createUser.mockResolvedValueOnce(user(4, { name: 'Dana' }));
        await wrapper.find('[data-testid="user-form"]').trigger('submit');
        await flushPromises();
        expect(wrapper.find('[data-testid="user-form"]').exists()).toBe(false);
        expect(api.users).toHaveBeenCalledTimes(2);
    });

    it('keeps the own row from changing its role or deactivating', async () => {
        const wrapper = await mountTab();

        expect(row(wrapper, 1).find('[data-action="deactivate"]').attributes('disabled')).toBeDefined();
        await row(wrapper, 1).find('[data-action="edit"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-testid="user-role"]').attributes('disabled')).toBeDefined();
    });

    it('asks before deactivating, and reactivates', async () => {
        const wrapper = await mountTab();
        api.deactivate.mockResolvedValue(user(2, { active: false }));

        await row(wrapper, 2).find('[data-action="deactivate"]').trigger('click');
        expect(api.deactivate).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('signed out at once');
        await wrapper.find('[data-testid="confirm-deactivate"]').trigger('click');
        await flushPromises();
        expect(api.deactivate).toHaveBeenCalledWith(2);

        api.reactivate.mockResolvedValue(user(3));
        await row(wrapper, 3).find('[data-action="reactivate"]').trigger('click');
        await flushPromises();
        expect(api.reactivate).toHaveBeenCalledWith(3);
    });

    it("manages a user's connections: change and revoke shares, transfer to someone else", async () => {
        api.userConnections.mockResolvedValue([
            { id: 9, name: 'Production', engine: 'PostgreSQL', type: 'pgsql', host: 'db', shares: [{ userId: 3, name: 'User 3', access: 'write' }] },
        ]);
        api.users.mockResolvedValue([user(1, { name: 'Me', role: 'admin', roleLabel: 'Administrator' }), user(2), user(3, { active: false }), user(4, { role: 'dba', roleLabel: 'Database Administrator' })]);
        const wrapper = await mountTab();

        await row(wrapper, 2).find('[data-action="connections"]').trigger('click');
        await flushPromises();
        expect(api.userConnections).toHaveBeenCalledWith(2);

        await wrapper.find('[data-testid="share-access"]').setValue('read');
        await flushPromises();
        expect(api.changeShare).toHaveBeenCalledWith(2, 9, 3, 'read');

        await wrapper.find('[data-action="revoke-share"]').trigger('click');
        await flushPromises();
        expect(api.revokeShare).toHaveBeenCalledWith(2, 9, 3);

        const targets = wrapper.findAll('[data-testid="transfer-to"] option').map((option) => option.attributes('value'));
        expect(targets).not.toContain('1');
        expect(targets).not.toContain('2');
        expect(targets).not.toContain('3');
        await wrapper.find('[data-testid="transfer-to"]').setValue('4');
        await wrapper.find('[data-action="transfer"]').trigger('click');
        await flushPromises();
        expect(api.transfer).toHaveBeenCalledWith(2, 9, 4);
    });

    it('resets a password', async () => {
        const wrapper = await mountTab();
        api.resetPassword.mockResolvedValue(user(2, { mustChangePassword: true }));

        await row(wrapper, 2).find('[data-action="reset-password"]').trigger('click');
        await wrapper.find('[data-testid="reset-password"]').setValue('Temp-pass-123');
        await wrapper.find('[data-testid="reset-password-confirmation"]').setValue('Temp-pass-123');
        await wrapper.find('[data-testid="reset-form"]').trigger('submit');
        await flushPromises();

        expect(api.resetPassword).toHaveBeenCalledWith(2, 'Temp-pass-123', 'Temp-pass-123');
    });
});
