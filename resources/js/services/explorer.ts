import { http, request } from '@/services/http';
import type {
    DatabaseMeta,
    ObjectDefinition,
    ObjectMeta,
    RoutineKind,
    RoutineMeta,
    SchemaMeta,
    SearchResult,
    TableStructure,
    TriggerMeta,
} from '@/types/explorer';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

type Params = Record<string, string | number | null | undefined>;

/** Drops empty values so optional parameters are not sent as "". */
function params(values: Params, refresh: boolean): Params {
    const result: Params = {};

    for (const [key, value] of Object.entries(values)) {
        if (value !== null && value !== undefined && value !== '') {
            result[key] = value;
        }
    }

    if (refresh) {
        result.refresh = 1;
    }

    return result;
}

const get = async <T>(url: string, query: Params): Promise<T> =>
    (await request<Envelope<T>>(() => http.get(url, { params: query }))).data;

/**
 * Client for the read-only explorer API. Object names travel as query parameters.
 * `refresh` bypasses the server's metadata cache (explorer "Refresh").
 */
export const explorerApi = {
    databases: (connectionId: number, refresh = false) =>
        get<DatabaseMeta[]>(routes.api.explorer(connectionId, 'databases'), params({}, refresh)),

    schemas: (connectionId: number, database: string, refresh = false) =>
        get<SchemaMeta[]>(routes.api.explorer(connectionId, 'schemas'), params({ database }, refresh)),

    objects: (connectionId: number, database: string, schema: string | null, refresh = false) =>
        get<ObjectMeta[]>(routes.api.explorer(connectionId, 'objects'), params({ database, schema }, refresh)),

    routines: (connectionId: number, database: string, schema: string | null, refresh = false) =>
        get<RoutineMeta[]>(routes.api.explorer(connectionId, 'routines'), params({ database, schema }, refresh)),

    triggers: (connectionId: number, database: string, schema: string | null, refresh = false) =>
        get<TriggerMeta[]>(routes.api.explorer(connectionId, 'triggers'), params({ database, schema }, refresh)),

    /** CREATE statement of a routine (by specificName) or a trigger (by table + name). */
    definition: (
        connectionId: number,
        target: { database: string; schema: string | null; type: RoutineKind | 'trigger'; name: string; table?: string | null },
        refresh = false,
    ) =>
        get<ObjectDefinition>(
            routes.api.explorer(connectionId, 'definition'),
            params({ database: target.database, schema: target.schema, type: target.type, name: target.name, table: target.table }, refresh),
        ),

    /** Objects of a database whose name contains `query`, across its schemas. */
    search: (connectionId: number, database: string, query: string) =>
        get<SearchResult>(routes.api.explorer(connectionId, 'search'), params({ database, q: query }, false)),

    structure: (connectionId: number, database: string, schema: string | null, table: string, refresh = false) =>
        get<TableStructure>(routes.api.explorer(connectionId, 'structure'), params({ database, schema, table }, refresh)),

    /** Clear the server's cached metadata of a connection (for the current user). */
    refresh: async (connectionId: number): Promise<void> => {
        await request(() => http.post(routes.api.explorer(connectionId, 'refresh')));
    },
};
