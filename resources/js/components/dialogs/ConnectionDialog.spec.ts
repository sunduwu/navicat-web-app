import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ConnectionDialog from '@/components/dialogs/ConnectionDialog.vue';
import { connectionsApi } from '@/services/connections';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import type { DatabaseEngine } from '@/types';

vi.mock('@/services/connections', () => ({
    connectionsApi: { create: vi.fn(), update: vi.fn(), testSettings: vi.fn(), list: vi.fn(), forgetHostKey: vi.fn() },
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
    sslModes: ['disable', 'prefer', 'require', 'verify_full'],
    sslFiles: true,
    queryExport: true,
    ssh: true,
    verified: true,
    ...extra,
});

const engines = [
    engine('mysql', 'MySQL'),
    engine('sqlsrv', 'Microsoft SQL Server', { defaultPort: 1433, sslModes: ['disable', 'require', 'verify_full'], sslFiles: false }),
    engine('sqlite', 'SQLite', { fileBased: true, defaultPort: null, sslModes: ['disable'], sslFiles: false, ssh: false }),
    engine('pgsql', 'PostgreSQL', { defaultPort: 5432, ssh: false }),
    engine('oracle', 'Oracle', { available: false, driverRegistered: false, plannedPhase: 8 }),
];

const stored = {
    ca: { subject: 'CN=Company CA', issuer: 'CN=Company CA', expiresAt: '2030-01-31T00:00:00+00:00', sha256: 'ab'.repeat(32) },
    cert: null,
    hasKey: false,
};

const savedProfile = {
    id: 7, name: 'TLS', color: null, folder: null, type: 'mysql', host: 'db', port: 3306, username: 'app', database: null,
    filePath: null, sslMode: 'verify_full', connectTimeout: 10, queryTimeout: 30, hasPassword: true, ssl: stored,
    ssh: { enabled: false, host: null, port: 22, username: null, auth: null, hasPassword: false, hasKey: false, hasPassphrase: false, hostKey: null },
};

const tunnel = {
    enabled: true, host: 'bastion.example.com', port: 22, username: 'tunnel', auth: 'key', hasPassword: false, hasKey: true, hasPassphrase: true,
    hostKey: { algorithm: 'ssh-ed25519', fingerprint: 'SHA256:' + 'a'.repeat(43) },
};


async function openDialog(profile: Record<string, unknown> | null = null) {
    const store = useConnectionsStore();
    const wrapper = mount(ConnectionDialog, { props: { engines }, attachTo: document.body });

    if (profile === null) {
        store.openCreate();
    } else {
        store.hydrate([{ ...savedProfile, ...profile } as never]);
        store.openEdit(7);
    }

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

    it('marks an engine untested on a real server in the list and under the select', async () => {
        const store = useConnectionsStore();
        const oracle = engine('oracle', 'Oracle Database', { defaultPort: 1521, supportsSchemas: true, requiredExtension: 'pdo_oci', sslModes: ['disable'], sslFiles: false, verified: false });
        const wrapper = mount(ConnectionDialog, { props: { engines: [engine('mysql', 'MySQL'), oracle] }, attachTo: document.body });
        store.openCreate();
        await wrapper.vm.$nextTick();

        const option = wrapper.findAll('#cd-type option').find((candidate) => candidate.text().includes('Oracle'));
        expect(option?.text()).toContain('untested on a real server');
        expect(wrapper.find('[data-test="engine-untested"]').exists()).toBe(false);

        await wrapper.find('#cd-type').setValue('oracle');
        expect(wrapper.find('[data-test="engine-untested"]').text()).toContain('untested on a real server');
        wrapper.unmount();
    });

    it('asks Oracle for a service name or SID and sends the choice', async () => {
        const store = useConnectionsStore();
        const oracle = engine('oracle', 'Oracle Database', { defaultPort: 1521, supportsSchemas: true, requiredExtension: 'pdo_oci', sslModes: ['disable'], sslFiles: false, verified: false });
        const wrapper = mount(ConnectionDialog, { props: { engines: [engine('mysql', 'MySQL'), oracle] }, attachTo: document.body });
        store.openCreate();
        await wrapper.vm.$nextTick();
        api.create.mockResolvedValue({ id: 3, name: 'HR' } as never);

        expect(wrapper.find('#cd-connect-by').exists()).toBe(false);
        await wrapper.find('#cd-type').setValue('oracle');
        expect(wrapper.find('label[for="cd-database"]').text()).toBe('Service name');

        await wrapper.find('#cd-connect-by').setValue('sid');
        expect(wrapper.find('label[for="cd-database"]').text()).toBe('SID');
        await wrapper.find('#cd-name').setValue('HR');
        await wrapper.find('#cd-host').setValue('10.0.0.5');
        await wrapper.find('#cd-user').setValue('hr');
        await wrapper.find('#cd-database').setValue('ORCL');
        await wrapper.find('form').trigger('submit');

        expect(api.create.mock.calls[0]?.[0]).toMatchObject({ type: 'oracle', database: 'ORCL', oracle_connect_by: 'sid' });
        wrapper.unmount();
    });

    it('sends no connect-by choice for other engines', async () => {
        const { wrapper } = await openDialog();
        api.create.mockResolvedValue({ id: 1, name: 'Prod' } as never);
        await wrapper.find('#cd-name').setValue('Prod');
        await wrapper.find('#cd-host').setValue('db.internal');
        await wrapper.find('#cd-user').setValue('app');
        await wrapper.find('form').trigger('submit');

        expect(api.create.mock.calls[0]?.[0]).not.toHaveProperty('oracle_connect_by');
        wrapper.unmount();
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

    it('asks for the password again when the server or user name of a saved connection changes', async () => {
        const { wrapper } = await openDialog({});
        api.update.mockResolvedValue(savedProfile as never);

        await wrapper.find('#cd-host').setValue('evil.example.net');
        await wrapper.find('form').trigger('submit');
        await new Promise((resolve) => setTimeout(resolve));

        expect(api.update).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Type the password again: the server or user name changed.');

        await wrapper.find('#cd-password').setValue('S3cret');
        await wrapper.find('form').trigger('submit');
        await new Promise((resolve) => setTimeout(resolve));
        expect(api.update).toHaveBeenCalledTimes(1);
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

    it('offers the TLS modes of the engine', async () => {
        const { wrapper } = await openDialog();
        const modes = () => wrapper.findAll('#cd-ssl option').map((option) => option.attributes('value'));

        expect(modes()).toEqual(['prefer', 'disable', 'require', 'verify_full']);
        await wrapper.find('#cd-type').setValue('sqlsrv');
        expect(modes()).toEqual(['require', 'disable', 'verify_full']);
        expect((wrapper.find('#cd-ssl').element as HTMLSelectElement).value).toBe('require');
        wrapper.unmount();
    });

    it('explains what the chosen mode checks', async () => {
        const { wrapper } = await openDialog();

        await wrapper.find('#cd-ssl').setValue('require');
        expect(wrapper.find('[data-testid="ssl-help"]').text()).toContain('does not check the certificate');
        await wrapper.find('#cd-ssl').setValue('verify_full');
        expect(wrapper.find('[data-testid="ssl-help"]').text()).toContain('host name');
        wrapper.unmount();
    });

    it('sends a chosen certificate file as text and leaves untouched ones out', async () => {
        const { wrapper } = await openDialog();
        api.create.mockResolvedValue({ id: 1, name: 'Prod' } as never);
        const pem = '-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n';

        await wrapper.find('#cd-name').setValue('Prod');
        await wrapper.find('#cd-ssl').setValue('verify_full');
        const input = wrapper.find('#cd-ssl-ca');
        Object.defineProperty(input.element, 'files', { value: [new File([pem], 'ca.pem')] });
        await input.trigger('change');
        await new Promise((resolve) => setTimeout(resolve));
        expect(wrapper.text()).toContain('ca.pem');

        await wrapper.find('form').trigger('submit');
        const payload = api.create.mock.calls[0]?.[0];
        expect(payload).toMatchObject({ ssl_mode: 'verify_full', ssl_ca: pem });
        expect(payload).not.toHaveProperty('ssl_cert');
        expect(payload).not.toHaveProperty('ssl_key');
        wrapper.unmount();
    });

    it('refuses a file larger than 64 KB without reading it', async () => {
        const { wrapper } = await openDialog();

        await wrapper.find('#cd-ssl').setValue('verify_full');
        const input = wrapper.find('#cd-ssl-ca');
        Object.defineProperty(input.element, 'files', { value: [new File(['x'.repeat(65537)], 'big.pem')] });
        await input.trigger('change');
        await new Promise((resolve) => setTimeout(resolve));

        expect(wrapper.text()).toContain('larger than 64 KB');
        wrapper.unmount();
    });

    it('describes a stored certificate and removes it on request', async () => {
        const { wrapper } = await openDialog({});
        api.update.mockResolvedValue(savedProfile as never);

        expect(wrapper.find('[data-testid="ssl-ca-stored"]').text()).toContain('CN=Company CA');
        expect(wrapper.find('[data-testid="ssl-ca-stored"]').text()).toContain('2030-01-31');
        await wrapper.find('form').trigger('submit');
        await new Promise((resolve) => setTimeout(resolve));
        expect(api.update.mock.calls[0]?.[1]).not.toHaveProperty('ssl_ca');

        // Saving closed the dialog: open it again.
        useConnectionsStore().openEdit(7);
        await wrapper.vm.$nextTick();
        await wrapper.find('[data-testid="ssl-ca-remove"]').trigger('click');
        expect(wrapper.text()).toContain('Removed when you save.');
        await wrapper.find('form').trigger('submit');
        expect(api.update.mock.calls[1]?.[1]).toMatchObject({ ssl_ca: null });
        wrapper.unmount();
    });

    it('takes no certificate files for SQL Server and says why', async () => {
        const { wrapper } = await openDialog();

        await wrapper.find('#cd-type').setValue('sqlsrv');
        await wrapper.find('#cd-ssl').setValue('verify_full');

        expect(wrapper.find('#cd-ssl-ca').exists()).toBe(false);
        expect(wrapper.text()).toContain('trust store');
        expect(wrapper.text()).not.toContain('Certificate verification and SSH tunnels arrive in Phase 8');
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

    describe('SSH tunnel', () => {
        const button = (wrapper: ReturnType<typeof mount>, label: string) => wrapper.findAll('button').find((candidate) => candidate.text().includes(label))!;

        it('is offered only where the engine allows it', async () => {
            const { wrapper } = await openDialog();
            expect(wrapper.find('#cd-ssh-enabled').exists()).toBe(true);
            expect(wrapper.text()).not.toContain('SSH tunnels arrive in Phase 8B');

            await wrapper.find('#cd-type').setValue('sqlite');
            expect(wrapper.find('#cd-ssh-enabled').exists()).toBe(false);

            await wrapper.find('#cd-type').setValue('pgsql');
            expect(wrapper.find('#cd-ssh-enabled').exists()).toBe(false);
            wrapper.unmount();
        });

        it('sends a password tunnel untrimmed', async () => {
            const { wrapper } = await openDialog();
            api.create.mockResolvedValue({ id: 1, name: 'Prod' } as never);

            await wrapper.find('#cd-name').setValue('Prod');
            await wrapper.find('#cd-ssh-enabled').setValue(true);
            await wrapper.find('#cd-ssh-host').setValue('bastion.example.com');
            await wrapper.find('#cd-ssh-user').setValue('tunnel');
            await wrapper.find('#cd-ssh-password').setValue(' pw with spaces ');
            await wrapper.find('form').trigger('submit');

            expect(api.create.mock.calls[0]?.[0].ssh).toEqual({
                enabled: true, host: 'bastion.example.com', port: 22, username: 'tunnel', auth: 'password', password: ' pw with spaces ',
            });
            wrapper.unmount();
        });

        it('sends nothing for the tunnel when it is off', async () => {
            const { wrapper } = await openDialog();
            api.create.mockResolvedValue({ id: 1, name: 'Prod' } as never);

            await wrapper.find('#cd-name').setValue('Prod');
            await wrapper.find('form').trigger('submit');

            expect(api.create.mock.calls[0]?.[0].ssh).toEqual({ enabled: false });
            wrapper.unmount();
        });

        it('keeps, replaces and removes stored secrets', async () => {
            const { wrapper } = await openDialog({ ssh: tunnel });
            api.update.mockResolvedValue({ ...savedProfile, ssh: tunnel } as never);

            expect(wrapper.find('[data-testid="ssh-key-stored"]').exists()).toBe(true);
            expect(wrapper.text()).toContain('Trusted: ssh-ed25519 SHA256:');

            await wrapper.find('form').trigger('submit');
            await new Promise((resolve) => setTimeout(resolve));
            const kept = api.update.mock.calls[0]?.[1].ssh;
            expect(kept).toMatchObject({ enabled: true, auth: 'key' });
            expect(kept).not.toHaveProperty('private_key');
            expect(kept).not.toHaveProperty('passphrase');

            useConnectionsStore().openEdit(7);
            await wrapper.vm.$nextTick();
            await wrapper.vm.$nextTick();
            await wrapper.find('[data-testid="ssh-passphrase-remove"]').trigger('click');
            const input = wrapper.find('#cd-ssh-key');
            Object.defineProperty(input.element, 'files', { value: [new File(['-----BEGIN OPENSSH PRIVATE KEY-----\nAAA\n'], 'id_ed25519')] });
            await input.trigger('change');
            await new Promise((resolve) => setTimeout(resolve));
            await wrapper.find('form').trigger('submit');

            expect(api.update.mock.calls[1]?.[1].ssh).toMatchObject({ passphrase: null, private_key: '-----BEGIN OPENSSH PRIVATE KEY-----\nAAA\n' });
            wrapper.unmount();
        });

        it('shows an unknown host key and trusts it on request', async () => {
            const { wrapper } = await openDialog();
            const fingerprint = 'SHA256:' + 'b'.repeat(43);
            api.testSettings.mockResolvedValueOnce({
                success: false, message: 'Not trusted yet.', errorCode: 'ssh_host_key_unverified', serverVersion: null, latencyMs: null, encrypted: false,
                hostKey: { algorithm: 'ssh-ed25519', fingerprint },
            });
            api.testSettings.mockResolvedValueOnce({ success: true, message: 'ok', errorCode: null, serverVersion: '16', latencyMs: 4, encrypted: false });
            api.create.mockResolvedValue({ id: 1, name: 'Prod' } as never);

            await wrapper.find('#cd-name').setValue('Prod');
            await wrapper.find('#cd-ssh-enabled').setValue(true);
            await wrapper.find('#cd-ssh-host').setValue('bastion.example.com');
            await wrapper.find('#cd-ssh-user').setValue('tunnel');
            await wrapper.find('#cd-ssh-password').setValue('pw');
            await button(wrapper, 'Test Connection').trigger('click');
            await new Promise((resolve) => setTimeout(resolve));

            const panel = wrapper.find('[data-testid="ssh-host-key-unverified"]');
            expect(panel.text()).toContain(fingerprint);
            await button(wrapper, 'Trust this key').trigger('click');
            await new Promise((resolve) => setTimeout(resolve));

            expect(api.testSettings.mock.calls[1]?.[0].ssh?.trusted_fingerprint).toBe(fingerprint);
            expect(wrapper.find('[data-testid="ssh-host-key-unverified"]').exists()).toBe(false);

            await wrapper.find('form').trigger('submit');
            expect(api.create.mock.calls[0]?.[0].ssh?.trusted_fingerprint).toBe(fingerprint);
            wrapper.unmount();
        });

        it('forgets a trusted key', async () => {
            const { wrapper } = await openDialog({ ssh: tunnel });
            api.forgetHostKey.mockResolvedValue({ ...savedProfile, ssh: { ...tunnel, hostKey: null } } as never);

            await button(wrapper, 'Forget key').trigger('click');
            await new Promise((resolve) => setTimeout(resolve));

            expect(api.forgetHostKey).toHaveBeenCalledWith(7);
            expect(wrapper.text()).toContain('Not verified yet');
            wrapper.unmount();
        });

        it('clears typed secrets when the dialog closes', async () => {
            const { store, wrapper } = await openDialog();

            await wrapper.find('#cd-ssh-enabled').setValue(true);
            await wrapper.find('#cd-ssh-password').setValue('typed-secret');
            store.closeDialog();
            await wrapper.vm.$nextTick();
            store.openCreate();
            await wrapper.vm.$nextTick();
            await wrapper.vm.$nextTick();
            await wrapper.find('#cd-ssh-enabled').setValue(true);

            expect((wrapper.find('#cd-ssh-password').element as HTMLInputElement).value).toBe('');
            wrapper.unmount();
        });
    });
});
