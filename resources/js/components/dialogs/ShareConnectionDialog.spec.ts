import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ShareConnectionDialog from '@/components/dialogs/ShareConnectionDialog.vue';
import { connectionsApi } from '@/services/connections';
import type { ConnectionProfile } from '@/types';

vi.mock('@/services/connections', () => ({
    connectionsApi: { shares: vi.fn(), shareCandidates: vi.fn(), share: vi.fn(), unshare: vi.fn() },
}));

const api = vi.mocked(connectionsApi);
const mysql = { id: 7, name: 'Production', type: 'mysql' } as unknown as ConnectionProfile;

describe('ShareConnectionDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        api.shares.mockResolvedValue([{ userId: 3, name: 'Ben', email: 'ben@example.com', active: true, access: 'write', grantedAt: null }]);
        api.shareCandidates.mockResolvedValue([{ id: 4, name: 'Dana', email: 'dana@example.com' }]);
    });

    it('lists, adds, changes and removes shares', async () => {
        const wrapper = mount(ShareConnectionDialog, { props: { connection: mysql } });
        await flushPromises();

        expect(wrapper.find('[data-share="3"]').text()).toContain('Ben');

        await wrapper.find('[data-testid="share-search"]').setValue('da');
        await wrapper.find('[data-testid="share-search"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        expect(api.shareCandidates).toHaveBeenLastCalledWith(7, 'da');

        await wrapper.find('[data-candidate="4"] [data-action="add-read"]').trigger('click');
        await flushPromises();
        expect(api.share).toHaveBeenCalledWith(7, 4, 'read');

        await wrapper.find('[data-share="3"] select').setValue('read');
        await flushPromises();
        expect(api.share).toHaveBeenLastCalledWith(7, 3, 'read');

        await wrapper.find('[data-share="3"] [data-action="unshare"]').trigger('click');
        await flushPromises();
        expect(api.unshare).toHaveBeenCalledWith(7, 3);
        expect(wrapper.text()).toContain('never see the password');
    });

    it('warns that a read-only share on SQL Server cannot run SQL', async () => {
        const wrapper = mount(ShareConnectionDialog, { props: { connection: { ...mysql, type: 'sqlsrv' } as ConnectionProfile } });
        await flushPromises();

        expect(wrapper.text()).toContain('SQL Server has no read-only mode: a read-only share can browse and export tables but cannot run SQL.');

        const plain = mount(ShareConnectionDialog, { props: { connection: mysql } });
        await flushPromises();
        expect(plain.text()).not.toContain('SQL Server has no read-only mode');
    });
});
