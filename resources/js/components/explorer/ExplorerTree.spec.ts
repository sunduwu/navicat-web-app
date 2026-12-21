import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ExplorerTree from '@/components/explorer/ExplorerTree.vue';
import type { ExplorerRow } from '@/types/explorer';

const rows: ExplorerRow[] = [
    { node: { id: 'a', label: 'shop', kind: 'database', expandable: true }, depth: 0, expanded: true, loading: false, error: null, parentId: null },
    { node: { id: 'a/1', label: 'customers', kind: 'table', expandable: false }, depth: 1, expanded: false, loading: false, error: null, parentId: 'a' },
    { node: { id: 'b', label: 'billing', kind: 'database', expandable: true }, depth: 0, expanded: false, loading: false, error: null, parentId: null },
];

describe('ExplorerTree', () => {
    it('renders an accessible tree with levels and expansion state', () => {
        const wrapper = mount(ExplorerTree, { props: { rows, selectedId: 'a' } });
        const items = wrapper.findAll('[role="treeitem"]');

        expect(items).toHaveLength(3);
        expect(items[0]!.attributes('aria-expanded')).toBe('true');
        expect(items[1]!.attributes('aria-level')).toBe('2');
        expect(items[1]!.attributes('aria-expanded')).toBeUndefined();
        expect(items[0]!.attributes('aria-selected')).toBe('true');
    });

    it('marks a connection shared by another user', () => {
        const shared: ExplorerRow[] = [
            { node: { id: 'conn:1', label: 'Prod', kind: 'connection', expandable: true, shared: true, detail: 'Shared by Ada · Read-only' }, depth: 0, expanded: false, loading: false, error: null, parentId: null },
            { node: { id: 'conn:2', label: 'Mine', kind: 'connection', expandable: true }, depth: 0, expanded: false, loading: false, error: null, parentId: null },
        ];
        const wrapper = mount(ExplorerTree, { props: { rows: shared, selectedId: null } });
        const items = wrapper.findAll('[role="treeitem"]');

        expect(items[0]!.find('[data-testid="shared-mark"]').exists()).toBe(true);
        expect(items[0]!.text()).toContain('Shared by Ada · Read-only');
        expect(items[1]!.find('[data-testid="shared-mark"]').exists()).toBe(false);
    });

    it('navigates with arrow keys and emits expand/collapse/open', async () => {
        const wrapper = mount(ExplorerTree, { props: { rows, selectedId: 'a' } });
        const tree = wrapper.find('[role="tree"]');

        await tree.trigger('keydown', { key: 'ArrowDown' });
        expect(wrapper.emitted('select')?.[0]?.[0]).toMatchObject({ id: 'a/1' });

        await tree.trigger('keydown', { key: 'ArrowLeft' });
        expect(wrapper.emitted('collapse')?.[0]?.[0]).toMatchObject({ id: 'a' });

        await wrapper.setProps({ selectedId: 'b' });
        await tree.trigger('keydown', { key: 'ArrowRight' });
        expect(wrapper.emitted('expand')?.[0]?.[0]).toMatchObject({ id: 'b' });

        await wrapper.setProps({ selectedId: 'a/1' });
        await tree.trigger('keydown', { key: 'ArrowLeft' });
        expect(wrapper.emitted('select')?.at(-1)?.[0]).toMatchObject({ id: 'a' });

        await tree.trigger('keydown', { key: 'Enter' });
        expect(wrapper.emitted('open')?.[0]?.[0]).toMatchObject({ id: 'a/1' });
    });

    it('toggles on chevron click without changing selection', async () => {
        const wrapper = mount(ExplorerTree, { props: { rows, selectedId: null } });

        await wrapper.findAll('button')[0]!.trigger('click');

        expect(wrapper.emitted('toggle')?.[0]?.[0]).toMatchObject({ id: 'a' });
        expect(wrapper.emitted('select')).toBeUndefined();
    });

    it('renders only a window of very large trees', () => {
        const many: ExplorerRow[] = Array.from({ length: 5000 }, (_, index) => ({
            node: { id: `t${index}`, label: `table_${index}`, kind: 'table', expandable: false },
            depth: 1,
            expanded: false,
            loading: false,
            error: null,
            parentId: null,
        }));

        const wrapper = mount(ExplorerTree, { props: { rows: many, selectedId: null } });
        const rendered = wrapper.findAll('[role="treeitem"]');

        expect(rendered.length).toBeGreaterThan(0);
        expect(rendered.length).toBeLessThan(200);
        // The scroll area still has the height of every row.
        expect(wrapper.find('[role="tree"] > div').attributes('style')).toContain(`height: ${5000 * 22}px`);
        // Exactly one rendered row is tabbable (roving tabindex).
        expect(rendered.filter((item) => item.attributes('tabindex') === '0')).toHaveLength(1);
    });
});
