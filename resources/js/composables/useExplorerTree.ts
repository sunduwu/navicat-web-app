import { computed, reactive, ref, type Ref } from 'vue';
import type { ExplorerChildLoader, ExplorerNode, ExplorerRow } from '@/types/explorer';

/**
 * State machine for a lazily-loaded tree.
 *
 * - Children are fetched only on first expansion and cached until refreshed.
 * - The tree is exposed as a flat list of visible rows so the view can be
 *   virtualised for very large schemas and keyboard navigation stays simple.
 * - Search filters over already-loaded nodes and keeps the ancestors of matches;
 *   it never triggers metadata queries by itself (CLAUDE.md §17).
 */
export function useExplorerTree(roots: Ref<ExplorerNode[]>, loadChildren: ExplorerChildLoader) {
    const children = reactive(new Map<string, ExplorerNode[]>());
    const expanded = reactive(new Set<string>());
    const loading = reactive(new Set<string>());
    const errors = reactive(new Map<string, string>());
    const query = ref('');

    async function load(node: ExplorerNode): Promise<void> {
        loading.add(node.id);
        errors.delete(node.id);

        try {
            children.set(node.id, await loadChildren(node));
        } catch (error) {
            errors.set(node.id, error instanceof Error ? error.message : 'Failed to load.');
            expanded.delete(node.id);
        } finally {
            loading.delete(node.id);
        }
    }

    async function expand(node: ExplorerNode): Promise<void> {
        if (!node.expandable || expanded.has(node.id)) {
            return;
        }

        expanded.add(node.id);

        if (!children.has(node.id)) {
            await load(node);
        }
    }

    function collapse(node: ExplorerNode): void {
        expanded.delete(node.id);
    }

    async function toggle(node: ExplorerNode): Promise<void> {
        if (expanded.has(node.id)) {
            collapse(node);
        } else {
            await expand(node);
        }
    }

    /** Drop cached descendants of a node and reload it if it is expanded. */
    async function refresh(node: ExplorerNode): Promise<void> {
        const stack = [...(children.get(node.id) ?? [])];

        while (stack.length > 0) {
            const descendant = stack.pop()!;
            stack.push(...(children.get(descendant.id) ?? []));
            children.delete(descendant.id);
            expanded.delete(descendant.id);
        }

        children.delete(node.id);

        if (expanded.has(node.id)) {
            await load(node);
        }
    }

    /**
     * Forget a node's loaded descendants and collapse it, without reloading (e.g. after
     * disconnecting: re-expanding must fetch again rather than show stale objects).
     */
    function reset(nodeId: string): void {
        const stack = [...(children.get(nodeId) ?? [])];

        while (stack.length > 0) {
            const descendant = stack.pop()!;
            stack.push(...(children.get(descendant.id) ?? []));
            children.delete(descendant.id);
            expanded.delete(descendant.id);
            errors.delete(descendant.id);
        }

        children.delete(nodeId);
        expanded.delete(nodeId);
        errors.delete(nodeId);
    }

    function collapseAll(): void {
        expanded.clear();
    }

    const normalizedQuery = computed(() => query.value.trim().toLowerCase());

    /** Ids of loaded nodes matching the search, plus all their ancestors. */
    const searchMatches = computed<Set<string> | null>(() => {
        const needle = normalizedQuery.value;

        if (needle === '') {
            return null;
        }

        const keep = new Set<string>();

        const visit = (node: ExplorerNode, ancestors: string[]): void => {
            if (node.label.toLowerCase().includes(needle)) {
                keep.add(node.id);
                ancestors.forEach((id) => keep.add(id));
            }

            for (const child of children.get(node.id) ?? []) {
                visit(child, [...ancestors, node.id]);
            }
        };

        roots.value.forEach((root) => visit(root, []));

        return keep;
    });

    const rows = computed<ExplorerRow[]>(() => {
        const result: ExplorerRow[] = [];
        const matches = searchMatches.value;

        const walk = (nodes: ExplorerNode[], depth: number, parentId: string | null): void => {
            for (const node of nodes) {
                if (matches !== null && !matches.has(node.id)) {
                    continue;
                }

                // While searching, expand loaded ancestors so matches are visible.
                const isExpanded = expanded.has(node.id) || (matches !== null && children.has(node.id));

                result.push({
                    node,
                    depth,
                    expanded: isExpanded,
                    loading: loading.has(node.id),
                    error: errors.get(node.id) ?? null,
                    parentId,
                });

                if (isExpanded) {
                    walk(children.get(node.id) ?? [], depth + 1, node.id);
                }
            }
        };

        walk(roots.value, 0, null);

        return result;
    });

    return {
        rows,
        query,
        expand,
        collapse,
        toggle,
        refresh,
        reset,
        collapseAll,
        isLoaded: (id: string) => children.has(id),
    };
}
