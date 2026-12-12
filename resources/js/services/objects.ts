import { http, request } from '@/services/http';
import type { TableLocation } from '@/types/data';
import type {
    MaintenanceAction,
    ObjectAction,
    ObjectActionPlan,
    ObjectActionResult,
    ObjectLocation,
    ObjectPlan,
    ObjectRead,
    ObjectSaved,
} from '@/types/objects';
import type { QueryRun } from '@/types/query';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

function location(loc: ObjectLocation): Record<string, string | null> {
    return { database: loc.database, schema: loc.schema, kind: loc.kind, name: loc.name, table: loc.table, lookupName: loc.lookupName };
}

/**
 * Client for the object editor API. A preview runs nothing; apply runs exactly the
 * previewed plan (its planHash) or is refused with `preview_mismatch`. A failed save is
 * an ApiError whose details.details is an ObjectSaveFailure.
 */
export const objectApi = {
    /** The live definition (never cached). Without a name: the engine's editor info only. */
    definition: async (loc: ObjectLocation): Promise<ObjectRead> =>
        (await request<Envelope<ObjectRead>>(() => http.get(routes.api.object(loc.connectionId), { params: location(loc) }))).data,

    preview: async (loc: ObjectLocation, statement: string, baseVersion: string | null): Promise<ObjectPlan> =>
        (await request<Envelope<ObjectPlan>>(() => http.post(routes.api.objectPreview(loc.connectionId), { ...location(loc), statement, baseVersion }))).data,

    apply: async (loc: ObjectLocation, statement: string, baseVersion: string | null, planHash: string): Promise<ObjectSaved> =>
        (
            await request<Envelope<ObjectSaved>>(() =>
                http.post(routes.api.objectApply(loc.connectionId), { ...location(loc), statement, baseVersion, planHash }, { timeout: 0 }),
            )
        ).data,

    /** dryRun: the plan, nothing runs. */
    action: async (
        loc: ObjectLocation,
        action: ObjectAction,
        options: { newName?: string; confirmName?: string; dryRun: boolean },
    ): Promise<ObjectActionPlan | ObjectActionResult> =>
        (
            await request<Envelope<ObjectActionPlan | ObjectActionResult>>(() =>
                http.post(routes.api.objectAction(loc.connectionId), { ...location(loc), action, ...options }, { timeout: options.dryRun ? undefined : 0 }),
            )
        ).data,

    maintenance: async (connectionId: number, table: TableLocation, action: MaintenanceAction, dryRun: boolean): Promise<ObjectActionPlan | { messages: string[] }> =>
        (
            await request<Envelope<ObjectActionPlan | { messages: string[] }>>(() =>
                http.post(routes.api.objectMaintenance(connectionId), { ...table, action, dryRun }, { timeout: dryRun ? undefined : 0 }),
            )
        ).data,

    /** Arguments are bound by the server, never written into SQL. */
    run: async (loc: ObjectLocation, args: (string | null)[]): Promise<QueryRun> =>
        (await request<Envelope<QueryRun>>(() => http.post(routes.api.objectRun(loc.connectionId), { ...location(loc), arguments: args }, { timeout: 0 }))).data,
};
