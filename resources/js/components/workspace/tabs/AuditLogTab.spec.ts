import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import AuditLogTab from '@/components/workspace/tabs/AuditLogTab.vue';
import { adminApi } from '@/services/admin';
import type { AuditEntry } from '@/types/admin';
import type { WorkspaceTab } from '@/types/workspace';

vi.mock('@/services/admin', () => ({ adminApi: { audit: vi.fn() } }));

const api = vi.mocked(adminApi);
const tab: WorkspaceTab = { id: 'audit:audit', kind: 'audit', title: 'Audit Log', params: {} };

const entry: AuditEntry = {
    id: 1,
    occurredAt: '2026-12-21T10:00:00+00:00',
    user: { id: 2, name: 'Ada' },
    action: 'connection.updated',
    ip: '10.0.0.1',
    connection: { id: 9, name: 'Production' },
    subject: null,
    context: { fields: 'host', password_changed: false },
};

describe('AuditLogTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        api.audit.mockResolvedValue({ data: [entry], meta: { page: 1, lastPage: 2, total: 51 } });
    });

    it('shows entries with their details and no way to change them', async () => {
        const wrapper = mount(AuditLogTab, { props: { tab } });
        await flushPromises();

        expect(api.audit).toHaveBeenCalledWith({ page: 1 });
        const text = wrapper.find('[data-entry="1"]').text();
        expect(text).toContain('connection.updated');
        expect(text).toContain('Ada');
        expect(text).toContain('Production');
        expect(text).toContain('fields: host');
        expect(text).toContain('password_changed: false');
        expect(wrapper.text()).toContain('51');
        expect(wrapper.findAll('button').map((b) => b.text())).not.toContain('Delete');
    });

    it('sends the filters and pages', async () => {
        const wrapper = mount(AuditLogTab, { props: { tab } });
        await flushPromises();

        await wrapper.find('[data-testid="audit-action"]').setValue('connection.');
        await wrapper.find('[data-testid="audit-from"]').setValue('2026-12-01');
        await wrapper.find('[data-testid="audit-to"]').setValue('2026-12-21');
        await wrapper.find('[data-testid="audit-filters"]').trigger('submit');
        await flushPromises();
        expect(api.audit).toHaveBeenLastCalledWith({ page: 1, action: 'connection.', from: '2026-12-01', to: '2026-12-21' });

        await wrapper.find('[data-testid="audit-next"]').trigger('click');
        await flushPromises();
        expect(api.audit).toHaveBeenLastCalledWith({ page: 2, action: 'connection.', from: '2026-12-01', to: '2026-12-21' });
        expect(wrapper.find('[data-testid="audit-next"]').attributes('disabled')).toBeDefined();
    });

    it('filters by the user or connection of an entry, and clears that filter', async () => {
        const wrapper = mount(AuditLogTab, { props: { tab } });
        await flushPromises();

        await wrapper.find('[data-filter="user"]').trigger('click');
        await flushPromises();
        expect(api.audit).toHaveBeenLastCalledWith({ page: 1, user: 2 });
        expect(wrapper.find('[data-testid="audit-chip-user"]').text()).toContain('Ada');

        await wrapper.find('[data-filter="connection"]').trigger('click');
        await flushPromises();
        expect(api.audit).toHaveBeenLastCalledWith({ page: 1, user: 2, connection: 9 });

        await wrapper.find('[data-testid="audit-chip-user"] button').trigger('click');
        await flushPromises();
        expect(api.audit).toHaveBeenLastCalledWith({ page: 1, connection: 9 });
    });
});
