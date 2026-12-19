import { http, request } from '@/services/http';
import type { ConnectionProfile, ConnectionSettingsPayload, ConnectionTestResult } from '@/types';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

const unwrap = async <T>(call: () => Promise<{ data: Envelope<T> }>): Promise<T> => (await request(call)).data;

/** Client for /api/connections. All database communication happens on the server. */
export const connectionsApi = {
    list: () => unwrap<ConnectionProfile[]>(() => http.get(routes.api.connections())),

    create: (payload: ConnectionSettingsPayload) =>
        unwrap<ConnectionProfile>(() => http.post(routes.api.connections(), payload)),

    update: (id: number, payload: ConnectionSettingsPayload) =>
        unwrap<ConnectionProfile>(() => http.put(routes.api.connection(id), payload)),

    remove: async (id: number): Promise<void> => {
        await request(() => http.delete(routes.api.connection(id)));
    },

    /** Forget the pinned SSH host key: nothing connects until a key is trusted again. */
    forgetHostKey: (id: number) => unwrap<ConnectionProfile>(() => http.delete(`${routes.api.connection(id)}/ssh-host-key`)),

    duplicate: (id: number) => unwrap<ConnectionProfile>(() => http.post(`${routes.api.connection(id)}/duplicate`)),

    test: (id: number) => unwrap<ConnectionTestResult>(() => http.post(`${routes.api.connection(id)}/test`)),

    testSettings: (payload: ConnectionSettingsPayload) =>
        unwrap<ConnectionTestResult>(() => http.post(routes.api.testSettings(), payload)),

    connect: (id: number) => unwrap<ConnectionProfile>(() => http.post(`${routes.api.connection(id)}/connect`)),

    reconnect: (id: number) => unwrap<ConnectionProfile>(() => http.post(`${routes.api.connection(id)}/reconnect`)),

    disconnect: (id: number) => unwrap<ConnectionProfile>(() => http.post(`${routes.api.connection(id)}/disconnect`)),
};
