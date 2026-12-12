import { Download } from 'lucide-vue-next';
import type { ExplorerNode } from '@/types/explorer';
import type { ExportTarget } from '@/types/exports';
import type { MenuEntry } from '@/types/menu';

export const EXPORT_HINT = 'Requires the “Export data” permission';

/**
 * What exporting an explorer node means: a table or view, or the tables of the place
 * they live in (a schema, or a database on engines without schemas). Null: nothing.
 */
export function exportTarget(node: ExplorerNode | null, supportsSchemas: boolean): ExportTarget | null {
    const location = node?.location;

    if (!node || !location?.database) {
        return null;
    }

    const place = { connectionId: location.connectionId, database: location.database, schema: location.schema ?? null };

    if ((node.kind === 'table' || node.kind === 'view') && location.object !== undefined) {
        return { kind: 'table', ...place, table: location.object, isView: node.kind === 'view' };
    }

    return node.kind === (supportsSchemas ? 'schema' : 'database') || (node.kind === 'object-group' && location.group === 'table')
        ? { kind: 'tables', ...place }
        : null;
}

/** The explorer's "Export…" or "Export Tables…" entry of a node. */
export function exportMenuEntries(
    node: ExplorerNode,
    context: { supportsSchemas: boolean; canExport: boolean; open: (target: ExportTarget) => void },
): MenuEntry[] {
    const target = exportTarget(node, context.supportsSchemas);

    if (!target) {
        return [];
    }

    return [
        {
            type: 'item',
            id: 'node-export',
            label: target.kind === 'tables' ? 'Export Tables…' : 'Export…',
            icon: Download,
            unavailable: context.canExport ? undefined : EXPORT_HINT,
            action: () => context.open(target),
        },
    ];
}
