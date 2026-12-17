import { FileCode2, FilePlus2, Upload } from 'lucide-vue-next';
import type { ExplorerNode } from '@/types/explorer';
import type { ImportTarget } from '@/types/imports';
import type { MenuEntry } from '@/types/menu';

/** Each permission an import needs, with its label as the roles screen shows it. */
const PERMISSION_LABELS: Record<string, string> = {
    'data.import': 'Import data',
    'records.modify': 'Modify records',
    'schema.modify': 'Modify schemas',
    'sql.execute': 'Execute SQL',
};

/** Rows need records.modify, a new table schema.modify; an SQL file may change anything. */
const NEEDS: Record<ImportTarget['kind'], string[]> = {
    table: ['data.import', 'records.modify'],
    'new-table': ['data.import', 'records.modify', 'schema.modify'],
    sql: ['data.import', 'sql.execute', 'schema.modify'],
};

/** Why the user cannot start this kind of import; undefined when they can. */
export function importHint(kind: ImportTarget['kind'], permissions: readonly string[]): string | undefined {
    const missing = NEEDS[kind].find((permission) => !permissions.includes(permission));

    return missing === undefined ? undefined : `Requires the “${PERMISSION_LABELS[missing]}” permission`;
}

/**
 * What importing into an explorer node means: rows into a table, or a new table or an SQL
 * file in the place tables live (a schema, or a database on engines without schemas).
 */
export function importTargets(node: ExplorerNode | null, supportsSchemas: boolean): ImportTarget[] {
    const location = node?.location;

    if (!node || !location?.database) {
        return [];
    }

    const place = { connectionId: location.connectionId, database: location.database, schema: location.schema ?? null };

    if (node.kind === 'table' && location.object !== undefined) {
        return [{ kind: 'table', ...place, table: location.object }];
    }

    return node.kind === (supportsSchemas ? 'schema' : 'database') || (node.kind === 'object-group' && location.group === 'table')
        ? [
              { kind: 'new-table', ...place },
              { kind: 'sql', ...place },
          ]
        : [];
}

const LABELS: Record<ImportTarget['kind'], string> = { table: 'Import…', 'new-table': 'Import into New Table…', sql: 'Run SQL File…' };
const ICONS = { table: Upload, 'new-table': FilePlus2, sql: FileCode2 };

/** The explorer's import entries of a node. */
export function importMenuEntries(
    node: ExplorerNode,
    context: { supportsSchemas: boolean; permissions: readonly string[]; open: (target: ImportTarget) => void },
): MenuEntry[] {
    return importTargets(node, context.supportsSchemas).map((target) => ({
        type: 'item',
        id: `node-import-${target.kind}`,
        label: LABELS[target.kind],
        icon: ICONS[target.kind],
        unavailable: importHint(target.kind, context.permissions),
        action: () => context.open(target),
    }));
}
