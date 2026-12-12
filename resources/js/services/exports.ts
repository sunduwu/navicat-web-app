import { http, request } from '@/services/http';
import type { DataExport, ExportList, ExportPayload } from '@/types/exports';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

/**
 * Client for the background exports API. Files are downloaded with a plain link
 * (routes.exportDownload), never through this client.
 */
export const exportsApi = {
    /** The user's newest exports, and whether a worker is there to run them. */
    list: (): Promise<ExportList> => request<ExportList>(() => http.get(routes.api.exports())),

    create: async (connectionId: number, payload: ExportPayload): Promise<DataExport> =>
        (await request<Envelope<DataExport>>(() => http.post(routes.api.createExport(connectionId), payload))).data,

    cancel: async (id: string): Promise<DataExport> => (await request<Envelope<DataExport>>(() => http.post(routes.api.cancelExport(id)))).data,

    remove: async (id: string): Promise<void> => {
        await request(() => http.delete(routes.api.export(id)));
    },
};
