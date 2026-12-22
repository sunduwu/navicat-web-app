import { http, request } from '@/services/http';
import type { JobData, ProcessData, StatusData, VariableData } from '@/types/monitor';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

const get = async <T>(connectionId: number, path: string): Promise<T> => (await request<Envelope<T>>(() => http.get(routes.api.monitor(connectionId, path)))).data;

/**
 * Client for the server monitor of one connection (Phase 9C).
 */
export const monitorApi = {
    processes: (connectionId: number): Promise<ProcessData> => get(connectionId, 'processes'),
    status: (connectionId: number): Promise<StatusData> => get(connectionId, 'status'),
    variables: (connectionId: number): Promise<VariableData> => get(connectionId, 'variables'),
    jobs: (connectionId: number): Promise<JobData> => get(connectionId, 'jobs'),

    stop: async (connectionId: number, id: string, fingerprint: string): Promise<void> => {
        await request(() => http.post(routes.api.monitor(connectionId, 'processes/stop'), { id, fingerprint }));
    },

    kill: async (connectionId: number, id: string, identity: string): Promise<void> => {
        await request(() => http.post(routes.api.monitor(connectionId, 'processes/kill'), { id, identity }));
    },
};
