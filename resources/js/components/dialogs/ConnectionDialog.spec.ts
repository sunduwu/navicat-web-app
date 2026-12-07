import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ConnectionDialog from '@/components/dialogs/ConnectionDialog.vue';
import { connectionsApi } from '@/services/connections';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import type { DatabaseEngine } from '@/types';

vi.mock('@/services/connections', () => ({
    connectionsApi: { create: vi.fn(), update: vi.fn(), testSettings: vi.fn(), list: vi.fn() },
}));

const api = vi.mocked(connectionsApi);

const engine = (type: string, label: string, extra: Partial<DatabaseEngine> = {}): DatabaseEngine => ({
    type,
    label,
    defaultPort: 3306,
    fileBased: false,
    supportsSchemas: false,
    objectTypes: [],
    requiredExtension: 'pdo_mysql',
    extensionLoaded: true,
    driverRegistered: true,
    available: true,
    plannedPhase: 2,
    ...extra,
});

const engines = [
    engine('mysql', 'MySQL'),
    engine('sqlite', 'SQLite', { fileBased: true, defaultPort: null }),
    engine('oracle', 'Oracle', { available: false, driverRegistered: false, plannedPhase: 8 }),
];

async function openDialog() {
    const store = useConnectionsStore();
    const wrapper = mount(ConnectionDialog, { props: { engines }, attachTo: document.body });
    store.openCreate();
    await wrapper.vm.$nextTick();
    await wrapper.vm.$nextTick();

    return { store, wrapper };
}

describe('ConnectionDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.resetAllMocks();
    });

    it('lists unavailable engines as disabled with the reason', async () => {
        const { wrapper } = await openDialog();
        const oracle = wrapper.findAll('#cd-type option').find((option) => option.text().includes('Oracle'));

        expect(oracle?.attributes('disabled')).toBeDefined();
        expect(oracle?.text()).toContain('Phase 8');
    });

    it('sends network settings with the password untrimmed', async () => {
        const { wrapper } = await openDialog();
        api.create.mockResolvedValue({ id: 1, name: 'Prod' } as never);

        await wrapper.find('#cd-name').setValue(' Prod ');
        await wrapper.find('#cd-host').setValue('db.internal');
        await wrapper.find('#cd-port').setValue('3307');
        await wrapper.find('#cd-user').setValue('app');
        await wrapper.find('#cd-password').setValue('  secret  ');
        await wrapper.find('form').trigger('submit');

        const payload = api.create.mock.calls[0]?.[0];
        expect(payload).toMatchObject({ name: 'Prod', type: 'mysql', host: 'db.internal', port: 3307, username: 'app', password: '  secret  ' });
        expect(payload).not.toHaveProperty('file_path');
        wrapper.unmount();
    });

    it('sends only the file path for SQLite', async () => {
        const { wrapper } = await openDialog();
        api.create.mockResolvedValue({ id: 2, name: 'Local' } as never);

        await wrapper.find('#cd-type').setValue('sqlite');
        await wrapper.find('#cd-name').setValue('Local');
        await wrapper.find('#cd-file').setValue('reports/app.sqlite');
        await wrapper.find('form').trigger('submit');

        const payload = api.create.mock.calls[0]?.[0];
        expect(payload).toMatchObject({ type: 'sqlite', file_path: 'reports/app.sqlite', ssl_mode: 'disable' });
        expect(payload).not.toHaveProperty('host');
        expect(payload).not.toHaveProperty('password');
        wrapper.unmount();
    });

    it('shows validation errors next to their fields', async () => {
        const { wrapper } = await openDialog();
        api.create.mockRejectedValue(new ApiError('Invalid', 'validation_failed', 422, { host: ['The host format is invalid.'] }));

        await wrapper.find('#cd-name').setValue('X');
        await wrapper.find('form').trigger('submit');
        await new Promise((resolve) => setTimeout(resolve));

        expect(wrapper.text()).toContain('The host format is invalid.');
        wrapper.unmount();
    });

    it('shows the result of a connection test', async () => {
        const { wrapper } = await openDialog();
        api.testSettings.mockResolvedValue({ success: false, message: 'Access denied.', errorCode: 'authentication_failed', serverVersion: null, latencyMs: null, encrypted: false });

        await wrapper.findAll('button').find((button) => button.text().includes('Test Connection'))!.trigger('click');
        await new Promise((resolve) => setTimeout(resolve));

        expect(wrapper.find('[data-testid="connection-test-result"]').text()).toContain('Access denied.');
        wrapper.unmount();
    });
});
