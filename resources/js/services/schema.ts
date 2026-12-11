import { http, request } from '@/services/http';
import type { TableLocation } from '@/types/data';
import type { SchemaApplied, SchemaChangeRequest, SchemaEditorInfo, SchemaPlan, TableActionRequest, TableDefinitionRead } from '@/types/schema';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

/**
 * Client for the table designer API. A preview runs nothing; apply runs exactly the
 * previewed plan (its planHash) or is refused with `preview_mismatch`.
 */
export const schemaApi = {
    definition: async (connectionId: number, location: TableLocation): Promise<TableDefinitionRead> =>
        (await request<Envelope<TableDefinitionRead>>(() => http.get(routes.api.schemaTable(connectionId), { params: location }))).data,

    /** What the engine's designer offers, for a new table in the database (and schema). */
    editorInfo: async (connectionId: number, location: { database: string; schema: string | null }): Promise<SchemaEditorInfo> =>
        (await request<Envelope<{ info: SchemaEditorInfo }>>(() => http.get(routes.api.schemaTable(connectionId), { params: location }))).data.info,

    preview: async (connectionId: number, change: SchemaChangeRequest): Promise<SchemaPlan> =>
        (await request<Envelope<SchemaPlan>>(() => http.post(routes.api.schemaPreview(connectionId), change))).data,

    /** On failure the ApiError's details.details carry `applied` and `failedIndex`. */
    apply: async (connectionId: number, change: SchemaChangeRequest & { planHash: string }): Promise<SchemaApplied> =>
        (await request<Envelope<SchemaApplied>>(() => http.post(routes.api.schemaApply(connectionId), change, { timeout: 0 }))).data,

    /** The plan of a table action; runs nothing. */
    previewAction: async (connectionId: number, action: TableActionRequest): Promise<SchemaPlan> =>
        (await request<Envelope<SchemaPlan>>(() => http.post(routes.api.schemaAction(connectionId), { ...action, dryRun: true }))).data,

    action: async (connectionId: number, action: TableActionRequest): Promise<SchemaApplied> =>
        (await request<Envelope<SchemaApplied>>(() => http.post(routes.api.schemaAction(connectionId), action, { timeout: 0 }))).data,
};
