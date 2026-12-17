import { http, request } from '@/services/http';
import type { CreateImportPayload, DataImport, DataImportDetail, ImportList, ReaderOptions, StartImportPayload } from '@/types/imports';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

/**
 * Client for the imports API. The file is sent in pieces at the offset the server
 * expects; rejected rows are downloaded with a plain link (routes.importRejected).
 */
export const importsApi = {
    /** The user's newest imports, and whether a worker is there to run them. */
    list: (): Promise<ImportList> => request<ImportList>(() => http.get(routes.api.imports())),

    create: async (connectionId: number, payload: CreateImportPayload): Promise<DataImport> =>
        (await request<Envelope<DataImport>>(() => http.post(routes.api.createImport(connectionId), payload))).data,

    append: async (id: string, offset: number, piece: Blob, signal?: AbortSignal): Promise<DataImport> =>
        (
            await request<Envelope<DataImport>>(() =>
                http.put(routes.api.importFile(id), piece, { params: { offset }, headers: { 'Content-Type': 'application/octet-stream' }, signal, timeout: 300_000 }),
            )
        ).data,

    get: async (id: string): Promise<DataImportDetail> => (await request<Envelope<DataImportDetail>>(() => http.get(routes.api.import(id)))).data,

    inspect: async (id: string, options: Partial<ReaderOptions>): Promise<DataImport> =>
        (await request<Envelope<DataImport>>(() => http.post(routes.api.inspectImport(id), options))).data,

    start: async (id: string, payload: StartImportPayload | Record<string, never>): Promise<DataImport> =>
        (await request<Envelope<DataImport>>(() => http.post(routes.api.startImport(id), payload))).data,

    cancel: async (id: string): Promise<DataImport> => (await request<Envelope<DataImport>>(() => http.post(routes.api.cancelImport(id)))).data,

    remove: async (id: string): Promise<void> => {
        await request(() => http.delete(routes.api.import(id)));
    },
};
