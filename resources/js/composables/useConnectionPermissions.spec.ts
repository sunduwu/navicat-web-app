import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import { profileCan, useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useConnectionsStore } from '@/stores/connections';
import type { ConnectionProfile } from '@/types';

const page = vi.hoisted(() => ({ props: { auth: { permissions: [] as string[] } } }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

function profile(id: number, extra: Partial<ConnectionProfile>): ConnectionProfile {
    return { id, name: `c${id}`, type: 'mysql', state: { status: 'connected' }, ...extra } as unknown as ConnectionProfile;
}

describe('useConnectionPermissions', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        page.props.auth.permissions = ['structure.view', 'sql.execute', 'records.modify', 'data.export'];
    });

    it("uses the connection's effective permissions", () => {
        useConnectionsStore().hydrate([
            profile(1, { access: 'read', ownerName: 'Olive', permissions: ['structure.view', 'sql.execute', 'data.export'] }),
            profile(2, { access: 'owner', ownerName: null, permissions: ['structure.view', 'sql.execute', 'records.modify', 'data.export'] }),
        ]);
        const id = ref<number | null>(1);
        let api!: ReturnType<typeof useConnectionPermissions>;
        mount(defineComponent({ setup: () => ((api = useConnectionPermissions(id)), () => h('div')) }));

        expect(api.can('records.modify')).toBe(false);
        expect(api.can('sql.execute')).toBe(true);
        expect(api.access.value).toBe('read');

        id.value = 2;
        expect(api.can('records.modify')).toBe(true);
        expect(api.access.value).toBe('owner');
    });

    it('falls back to the global permissions until the connection is known', () => {
        expect(profileCan(undefined, ['records.modify'], 'records.modify')).toBe(true);
        expect(profileCan({ permissions: [] } as unknown as ConnectionProfile, ['records.modify'], 'records.modify')).toBe(false);
        // A profile from an older payload without permissions behaves like before.
        expect(profileCan({} as ConnectionProfile, ['records.modify'], 'records.modify')).toBe(true);
    });
});
