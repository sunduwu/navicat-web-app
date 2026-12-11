import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { useExplorerTree } from '@/composables/useExplorerTree';
import type { ExplorerNode } from '@/types/explorer';

const node = (id: string, label: string, expandable = true): ExplorerNode => ({
    id,
    label,
    kind: expandable ? 'database' : 'table',
    expandable,
});

const children: Record<string, ExplorerNode[]> = {
    a: [node('a/1', 'customers', false), node('a/2', 'orders', false)],
    b: [node('b/1', 'invoices', false)],
};

function setup() {
    const loader = vi.fn(async (parent: ExplorerNode) => children[parent.id] ?? []);
    const tree = useExplorerTree(ref([node('a', 'shop'), node('b', 'billing')]), loader);

    return { tree, loader };
}

describe('useExplorerTree', () => {
    it('lists roots collapsed without loading anything', () => {
        const { tree, loader } = setup();

        expect(tree.rows.value.map((row) => row.node.id)).toEqual(['a', 'b']);
        expect(loader).not.toHaveBeenCalled();
    });

    it('lazy-loads children once and caches them', async () => {
        const { tree, loader } = setup();
        const shop = tree.rows.value[0]!.node;

        await tree.expand(shop);
        expect(tree.rows.value.map((row) => row.node.id)).toEqual(['a', 'a/1', 'a/2', 'b']);
        expect(tree.rows.value[1]).toMatchObject({ depth: 1, parentId: 'a' });

        tree.collapse(shop);
        await tree.expand(shop);
        expect(loader).toHaveBeenCalledTimes(1);
    });

    it('records loader errors and collapses the node', async () => {
        const loader = vi.fn(async () => {
            throw new Error('Access denied');
        });
        const tree = useExplorerTree(ref([node('a', 'shop')]), loader);

        await tree.expand(tree.rows.value[0]!.node);

        expect(tree.rows.value[0]).toMatchObject({ expanded: false, error: 'Access denied', loading: false });
    });

    it('refresh drops cached children and reloads expanded nodes', async () => {
        const { tree, loader } = setup();
        const shop = tree.rows.value[0]!.node;

        await tree.expand(shop);
        await tree.refresh(shop);

        expect(loader).toHaveBeenCalledTimes(2);
        expect(tree.rows.value).toHaveLength(4);
    });

    it('search filters loaded nodes and keeps their ancestors', async () => {
        const { tree } = setup();
        await tree.expand(tree.rows.value[0]!.node);
        await tree.expand(tree.rows.value.find((row) => row.node.id === 'b')!.node);
        tree.collapseAll();

        tree.query.value = 'INV';
        expect(tree.rows.value.map((row) => row.node.id)).toEqual(['b', 'b/1']);

        tree.query.value = '';
        expect(tree.rows.value.map((row) => row.node.id)).toEqual(['a', 'b']);
    });

    it('reset forgets a branch without reloading it', async () => {
        const { tree, loader } = setup();
        const shop = tree.rows.value[0]!.node;

        await tree.expand(shop);
        tree.reset('a');

        expect(tree.rows.value.map((row) => row.node.id)).toEqual(['a', 'b']);
        expect(tree.isLoaded('a')).toBe(false);
        expect(loader).toHaveBeenCalledTimes(1);

        await tree.expand(shop);
        expect(loader).toHaveBeenCalledTimes(2);
    });
});
